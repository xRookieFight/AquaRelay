<?php

/*
 *
 *                            _____      _
 *     /\                    |  __ \    | |
 *    /  \   __ _ _   _  __ _| |__) |___| | __ _ _   _
 *   / /\ \ / _` | | | |/ _` |  _  // _ \ |/ _` | | | |
 *  / ____ \ (_| | |_| | (_| | | \ \  __/ | (_| | |_| |
 * /_/    \_\__, |\__,_|\__,_|_|  \_\___|_|\__,_|\__, |
 *               |_|                              |___/
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author AquaRelay Team
 * @link https://www.aquarelay.dev/
 *
 */

declare(strict_types=1);

namespace aquarelay\server;

use aquarelay\config\category\ServerSettings;
use aquarelay\network\TransportType;
use aquarelay\ProxyServer;
use function array_fill_keys;
use function array_filter;
use function array_is_list;
use function array_values;
use function count;
use function in_array;
use function is_array;
use function is_string;
use function random_int;
use function rtrim;
use function strpos;
use function strrpos;
use function strtolower;
use function substr;
use function trim;
use function usort;

class ServerManager
{
	/** @var array<string, BackendServer> */
	private array $servers = [];

	/** @var array<string, list<string>> */
	private array $groups = [];

	/** @var array<string, string> */
	private array $groupStrategies = [];

	/** @var array<string, string> normalized host => server or group name */
	private array $forcedHosts = [];

	private ?string $defaultGroup = null;
	private ?string $fallbackGroup = null;

	/** @var array<string, int> */
	private array $roundRobinIndexes = [];

	/** @var (\Closure(BackendServer): int)|null */
	private ?\Closure $playerCountProvider = null;

	public function __construct(private readonly ServerSettings $serverSettings)
	{
		$defaultGroup = $this->serverSettings->getDefaultGroup();
		$this->defaultGroup = ($defaultGroup !== null && trim($defaultGroup) !== '') ? trim($defaultGroup) : null;

		$fallbackGroup = $this->serverSettings->getFallbackGroup();
		$this->fallbackGroup = ($fallbackGroup !== null && trim($fallbackGroup) !== '') ? trim($fallbackGroup) : null;

		foreach ($this->serverSettings->getGroups() as $groupName => $groupData) {
			$this->loadGroup((string) $groupName, $groupData);
		}

		foreach ($this->serverSettings->getForcedHosts() as $host => $target) {
			$this->addForcedHost((string) $host, $target);
		}

		foreach ($this->serverSettings->getServers() as $name => $data) {
			$serverName = (string) $name;
			if (!is_array($data)) {
				continue;
			}
			$server = BackendServer::create(
				$serverName,
				(string) $data['address'],
				(int) $data['port'],
				(int) ($data['priority'] ?? 1),
				$this->parseTransport($serverName, $data['transport'] ?? 'auto'),
				(int) ($data['weight'] ?? 1)
			);
			$this->servers[$serverName] = $server;

			$serverGroups = $data['groups'] ?? (isset($data['group']) ? [$data['group']] : []);
			if (is_string($serverGroups)) {
				$serverGroups = [$serverGroups];
			}
			if (is_array($serverGroups)) {
				foreach ($serverGroups as $g) {
					if (is_string($g) && $g !== '') {
						$this->addToGroup($g, $serverName);
					}
				}
			}
		}
	}

	/**
	 * Overrides how online player counts are queried for the least-players strategy.
	 *
	 * @param (\Closure(BackendServer): int)|null $provider
	 */
	public function setPlayerCountProvider(?\Closure $provider) : void
	{
		$this->playerCountProvider = $provider;
	}

	/**
	 * Registers a backend server at runtime.
	 *
	 * @param list<string> $groups Optional groups to add this server to
	 */
	public function register(BackendServer $server, array $groups = []) : bool
	{
		$name = $server->getName();
		if ($name === '' || isset($this->servers[$name])) {
			return false;
		}

		$this->servers[$name] = $server;

		foreach ($groups as $group) {
			if ($group !== '') {
				$this->addToGroup($group, $name);
			}
		}

		return true;
	}

	/**
	 * Unregisters a backend server by name at runtime.
	 */
	public function unregister(string $name) : bool
	{
		if (!isset($this->servers[$name])) {
			return false;
		}

		unset($this->servers[$name]);

		foreach ($this->groups as $groupName => $members) {
			$this->groups[$groupName] = array_values(array_filter(
				$members,
				static fn(string $member) : bool => $member !== $name
			));
		}

		return true;
	}

	public function addToGroup(string $group, string $serverName) : void
	{
		if (!isset($this->groups[$group])) {
			$this->groups[$group] = [];
		}
		if (!in_array($serverName, $this->groups[$group], true)) {
			$this->groups[$group][] = $serverName;
		}
	}

	/** @return list<BackendServer> */
	public function getAll() : array
	{
		return array_values($this->servers);
	}

	public function get(string $name) : ?BackendServer
	{
		return $this->servers[$name] ?? null;
	}

	public function getByAddress(string $address, int $port) : ?BackendServer
	{
		$needle = strtolower($address);
		foreach ($this->servers as $server) {
			if (strtolower($server->getAddress()) === $needle && $server->getPort() === $port) {
				return $server;
			}
		}

		return null;
	}

	/**
	 * Returns all registered backend servers belonging to the given group.
	 *
	 * @return list<BackendServer>
	 */
	public function getGroup(string $name) : array
	{
		if (!isset($this->groups[$name])) {
			return [];
		}

		$result = [];
		foreach ($this->groups[$name] as $serverName) {
			if (isset($this->servers[$serverName])) {
				$result[] = $this->servers[$serverName];
			}
		}

		return $result;
	}

	/**
	 * Returns all configured groups mapped to their registered backend servers.
	 *
	 * @return array<string, list<BackendServer>>
	 */
	public function getGroups() : array
	{
		$result = [];
		foreach ($this->groups as $groupName => $_) {
			$result[$groupName] = $this->getGroup($groupName);
		}

		return $result;
	}

	/**
	 * Strips port and brackets from a client ServerAddress value and lowercases the host.
	 * Preserves bare IPv6 literals containing multiple colons.
	 */
	public static function normalizeHost(string $serverAddress) : string
	{
		$address = trim($serverAddress);
		if ($address === '') {
			return '';
		}

		if ($address[0] === '[') {
			$end = strpos($address, ']');
			if ($end === false) {
				return '';
			}

			return strtolower(substr($address, 1, $end - 1));
		}

		// A single colon means host:port, two or more colons means a bare IPv6 address without a port.
		$firstColon = strpos($address, ':');
		if ($firstColon !== false && $firstColon === strrpos($address, ':')) {
			$address = substr($address, 0, $firstColon);
		}

		return strtolower(rtrim($address, '.'));
	}

	/**
	 * @return array<string, string>
	 */
	public function getForcedHosts() : array
	{
		return $this->forcedHosts;
	}

	public function addForcedHost(string $host, string $target) : void
	{
		$normalized = self::normalizeHost($host);
		$target = trim($target);
		if ($normalized !== '' && $target !== '') {
			$this->forcedHosts[$normalized] = $target;
		}
	}

	public function removeForcedHost(string $host) : void
	{
		unset($this->forcedHosts[self::normalizeHost($host)]);
	}

	/**
	 * Selects a backend server using forced-hosts routing if the hostname matches a server or group,
	 * otherwise falls back to default selection.
	 *
	 * @param list<string> $excluded Server names to exclude
	 *
	 * @throws ServerException If no server is available
	 */
	public function selectForHost(?string $serverAddress, array $excluded = []) : BackendServer
	{
		if ($serverAddress !== null) {
			$host = self::normalizeHost($serverAddress);
			if ($host !== '' && isset($this->forcedHosts[$host])) {
				$target = $this->forcedHosts[$host];

				$server = $this->get($target);
				if ($server !== null && !in_array($server->getName(), $excluded, true)) {
					return $server;
				}

				if (isset($this->groups[$target])) {
					try {
						return $this->select($excluded, $target);
					} catch (ServerException) {
					}
				}
			}
		}

		return $this->select($excluded);
	}

	/**
	 * Selects a backend server using the configured strategy.
	 *
	 * @param list<string> $excluded Server names to exclude
	 *
	 * @throws ServerException If no server is available
	 */
	public function select(array $excluded = [], ?string $group = null) : BackendServer
	{
		$effectiveGroup = $group ?? $this->defaultGroup;
		$candidates = $effectiveGroup !== null ? $this->getGroup($effectiveGroup) : $this->getAll();

		if ($excluded !== []) {
			$excludedSet = array_fill_keys($excluded, true);
			$candidates = array_values(array_filter(
				$candidates,
				static fn(BackendServer $server) : bool => !isset($excludedSet[$server->getName()])
			));
		}

		if ($candidates === []) {
			throw new ServerException('No backend servers available');
		}

		$strategy = ($effectiveGroup !== null && isset($this->groupStrategies[$effectiveGroup]))
			? $this->groupStrategies[$effectiveGroup]
			: $this->serverSettings->getSelectionStrategy();

		return match ($strategy) {
			'random' => $candidates[random_int(0, count($candidates) - 1)],
			'round-robin' => $this->roundRobin($candidates, $effectiveGroup ?? '__all__'),
			'least-players' => $this->leastPlayers($candidates),
			'weighted' => $this->weighted($candidates),
			default => $this->priority($candidates)
		};
	}

	/**
	 * Selects a fallback server, never returning $failed or an excluded server.
	 * Tries the group(s) of $failed, then the configured fallback group, then the default selection.
	 *
	 * @param list<string> $excluded Server names to exclude
	 *
	 * @throws ServerException If no fallback server is available
	 */
	public function selectFallback(?BackendServer $failed, array $excluded = []) : BackendServer
	{
		$allExcluded = $excluded;
		if ($failed !== null) {
			$allExcluded[] = $failed->getName();

			foreach ($this->getGroupsForServer($failed->getName()) as $groupName) {
				try {
					return $this->select($allExcluded, $groupName);
				} catch (ServerException) {
				}
			}
		}

		if ($this->fallbackGroup !== null) {
			try {
				return $this->select($allExcluded, $this->fallbackGroup);
			} catch (ServerException) {
			}
		}

		return $this->select($allExcluded, null);
	}

	private function loadGroup(string $groupName, mixed $data) : void
	{
		if (!is_array($data)) {
			return;
		}

		if (array_is_list($data)) {
			$this->groups[$groupName] = [];
			foreach ($data as $member) {
				if (is_string($member) && $member !== '') {
					$this->addToGroup($groupName, $member);
				}
			}
			return;
		}

		$this->groups[$groupName] = [];
		if (isset($data['strategy']) && is_string($data['strategy']) && trim($data['strategy']) !== '') {
			$this->groupStrategies[$groupName] = trim($data['strategy']);
		}

		$members = $data['servers'] ?? [];
		if (is_array($members)) {
			foreach ($members as $member) {
				if (is_string($member) && $member !== '') {
					$this->addToGroup($groupName, $member);
				}
			}
		}
	}

	/**
	 * @return list<string>
	 */
	private function getGroupsForServer(string $serverName) : array
	{
		$result = [];
		foreach ($this->groups as $groupName => $members) {
			if (in_array($serverName, $members, true)) {
				$result[] = $groupName;
			}
		}

		return $result;
	}

	private function parseTransport(string $name, mixed $value) : ?TransportType
	{
		if ($value === 'auto') {
			return null;
		}

		return (is_string($value) ? TransportType::tryFrom($value) : null)
			?? throw new ServerException("Invalid transport of server '$name', expected raknet, nethernet or auto");
	}

	/**
	 * @param non-empty-list<BackendServer> $servers
	 */
	private function priority(array $servers) : BackendServer
	{
		usort(
			$servers,
			static fn(BackendServer $a, BackendServer $b) : int => $a->getPriority() <=> $b->getPriority()
		);
		return $servers[0];
	}

	/**
	 * @param non-empty-list<BackendServer> $servers
	 */
	private function roundRobin(array $servers, string $bucket) : BackendServer
	{
		$index = $this->roundRobinIndexes[$bucket] ?? 0;
		$server = $servers[$index % count($servers)];
		$this->roundRobinIndexes[$bucket] = $index + 1;
		return $server;
	}

	/**
	 * @param non-empty-list<BackendServer> $servers
	 */
	private function leastPlayers(array $servers) : BackendServer
	{
		$best = $servers[0];
		$bestCount = $this->getPlayerCount($best);

		$count = count($servers);
		for ($i = 1; $i < $count; ++$i) {
			$candidate = $servers[$i];
			$candidateCount = $this->getPlayerCount($candidate);
			if (
				$candidateCount < $bestCount ||
				($candidateCount === $bestCount && $candidate->getPriority() < $best->getPriority())
			) {
				$best = $candidate;
				$bestCount = $candidateCount;
			}
		}

		return $best;
	}

	/**
	 * @param non-empty-list<BackendServer> $servers
	 */
	private function weighted(array $servers) : BackendServer
	{
		$totalWeight = 0;
		foreach ($servers as $server) {
			if ($server->getWeight() > 0) {
				$totalWeight += $server->getWeight();
			}
		}

		if ($totalWeight <= 0) {
			return $servers[random_int(0, count($servers) - 1)];
		}

		$roll = random_int(1, $totalWeight);
		foreach ($servers as $server) {
			$weight = $server->getWeight();
			if ($weight <= 0) {
				continue;
			}
			$roll -= $weight;
			if ($roll <= 0) {
				return $server;
			}
		}

		return $servers[count($servers) - 1];
	}

	private function getPlayerCount(BackendServer $server) : int
	{
		if ($this->playerCountProvider !== null) {
			return ($this->playerCountProvider)($server);
		}

		$proxy = ProxyServer::getInstance();
		if ($proxy === null) {
			return 0;
		}

		$count = 0;
		$name = $server->getName();
		foreach ($proxy->getOnlinePlayers() as $player) {
			if ($player->getBackendServer()?->getName() === $name) {
				++$count;
			}
		}

		return $count;
	}
}
