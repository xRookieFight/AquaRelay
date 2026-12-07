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

namespace aquarelay\permission;

use aquarelay\config\ProxyConfig;
use function array_is_list;
use function array_map;
use function array_merge;
use function array_unique;
use function array_values;
use function is_array;
use function is_string;
use function str_ends_with;
use function str_starts_with;
use function strtolower;
use function substr;
use function substr_count;
use const PHP_INT_MAX;

class PermissionManager
{
	/** @var array<string, list<string>> */
	private array $playerPermissions = [];

	/** @var array<string, list<string>> */
	private array $playerGroups = [];

	/** @var array<string, PermissionGroup> */
	private array $groups = [];

	private ?string $defaultGroup = null;

	/** @var array<string, list<PermissionAttachment>> */
	private array $attachments = [];

	public function __construct(ProxyConfig $config)
	{
		$settings = $config->getPermissionSettings();

		$defaultGroup = $settings->getDefaultGroup();
		$this->defaultGroup = $defaultGroup !== null ? strtolower($defaultGroup) : null;

		foreach ($settings->getGroups() as $groupName => $groupData) {
			$this->loadGroup((string) $groupName, $groupData);
		}

		foreach ($settings->getPlayers() as $identifier => $entry) {
			$this->loadPlayerEntry((string) $identifier, $entry);
		}
	}

	public function hasPermission(string $playerName, string $permission, ?string $xuid = null) : bool
	{
		$requested = strtolower($permission);
		$nameKey = strtolower($playerName);
		$xuidKey = ($xuid !== null && $xuid !== '') ? strtolower($xuid) : null;

		// Highest priority: runtime attachments (XUID and name).
		$attachmentRules = [];
		if ($xuidKey !== null) {
			foreach ($this->attachments[$xuidKey] ?? [] as $attachment) {
				$this->collectAttachmentRules($attachment, $attachmentRules);
			}
		}
		if ($nameKey !== '' && $nameKey !== $xuidKey) {
			foreach ($this->attachments[$nameKey] ?? [] as $attachment) {
				$this->collectAttachmentRules($attachment, $attachmentRules);
			}
		}
		$decision = $this->evaluateLevel($attachmentRules, $requested);
		if ($decision !== null) {
			return $decision;
		}

		// Direct player permissions: XUID entry takes precedence over name entry.
		if ($xuidKey !== null && isset($this->playerPermissions[$xuidKey])) {
			$decision = $this->evaluateLevel($this->parseNodeList($this->playerPermissions[$xuidKey]), $requested);
			if ($decision !== null) {
				return $decision;
			}
		}

		if ($nameKey !== '' && $nameKey !== $xuidKey && isset($this->playerPermissions[$nameKey])) {
			$decision = $this->evaluateLevel($this->parseNodeList($this->playerPermissions[$nameKey]), $requested);
			if ($decision !== null) {
				return $decision;
			}
		}

		// Assigned groups evaluated breadth first by inheritance depth.
		$assignedGroups = [];
		if ($xuidKey !== null && isset($this->playerGroups[$xuidKey])) {
			$assignedGroups = array_merge($assignedGroups, $this->playerGroups[$xuidKey]);
		}
		if ($nameKey !== '' && $nameKey !== $xuidKey && isset($this->playerGroups[$nameKey])) {
			$assignedGroups = array_merge($assignedGroups, $this->playerGroups[$nameKey]);
		}
		$assignedGroups = array_values(array_unique($assignedGroups));

		$visited = [];
		$decision = $this->evaluateGroupHierarchy($assignedGroups, $requested, $visited);
		if ($decision !== null) {
			return $decision;
		}

		// Fallback to default group hierarchy if configured and not already visited.
		if ($this->defaultGroup !== null && !isset($visited[$this->defaultGroup])) {
			$decision = $this->evaluateGroupHierarchy([$this->defaultGroup], $requested, $visited);
			if ($decision !== null) {
				return $decision;
			}
		}

		return false;
	}

	public function addAttachment(string $playerName, PermissionAttachment $attachment) : void
	{
		$this->attachments[strtolower($playerName)][] = $attachment;
	}

	public function removeAttachment(string $playerName, PermissionAttachment $attachment) : bool
	{
		$key = strtolower($playerName);
		if (!isset($this->attachments[$key])) {
			return false;
		}

		$removed = false;
		$remaining = [];
		foreach ($this->attachments[$key] as $existing) {
			if ($existing === $attachment) {
				$removed = true;
				continue;
			}
			$remaining[] = $existing;
		}

		if ($remaining === []) {
			unset($this->attachments[$key]);
		} else {
			$this->attachments[$key] = $remaining;
		}

		return $removed;
	}

	public function addGroup(PermissionGroup $group) : void
	{
		$this->groups[$group->getName()] = $group;
	}

	public function getGroup(string $name) : ?PermissionGroup
	{
		return $this->groups[strtolower($name)] ?? null;
	}

	/**
	 * @return array<string, PermissionGroup>
	 */
	public function getGroups() : array
	{
		return $this->groups;
	}

	public function getDefaultGroup() : ?string
	{
		return $this->defaultGroup;
	}

	public function setDefaultGroup(?string $groupName) : void
	{
		$this->defaultGroup = ($groupName !== null && $groupName !== '') ? strtolower($groupName) : null;
	}

	/**
	 * @param list<string> $groups
	 */
	public function setPlayerGroups(string $identifier, array $groups) : void
	{
		$this->playerGroups[strtolower($identifier)] = array_values(array_map('strtolower', $groups));
	}

	/**
	 * @return list<string>
	 */
	public function getPlayerGroups(string $playerName, ?string $xuid = null) : array
	{
		$groups = [];
		if ($xuid !== null && $xuid !== '') {
			$groups = array_merge($groups, $this->playerGroups[strtolower($xuid)] ?? []);
		}
		$nameKey = strtolower($playerName);
		if ($nameKey !== '' && ($xuid === null || $nameKey !== strtolower($xuid))) {
			$groups = array_merge($groups, $this->playerGroups[$nameKey] ?? []);
		}
		if ($this->defaultGroup !== null) {
			$groups[] = $this->defaultGroup;
		}

		return array_values(array_unique($groups));
	}

	private function loadGroup(string $name, mixed $data) : void
	{
		if (!is_array($data)) {
			return;
		}

		if (array_is_list($data)) {
			$perms = $this->extractStringList($data);
			$this->groups[strtolower($name)] = new PermissionGroup($name, $perms, []);
			return;
		}

		$perms = $this->extractStringList($data['permissions'] ?? []);
		$parents = $this->extractStringList($data['inherit'] ?? $data['parents'] ?? []);
		$this->groups[strtolower($name)] = new PermissionGroup($name, $perms, $parents);
	}

	private function loadPlayerEntry(string $identifier, mixed $entry) : void
	{
		$key = strtolower($identifier);
		if (!is_array($entry)) {
			return;
		}

		if (array_is_list($entry)) {
			$this->playerPermissions[$key] = array_map('strtolower', $this->extractStringList($entry));
			return;
		}

		if (isset($entry['permissions'])) {
			$this->playerPermissions[$key] = array_map('strtolower', $this->extractStringList($entry['permissions']));
		}

		$groups = $this->extractStringList($entry['groups'] ?? $entry['group'] ?? []);
		if ($groups !== []) {
			$this->playerGroups[$key] = array_map('strtolower', $groups);
		}
	}

	/**
	 * @return list<string>
	 */
	private function extractStringList(mixed $raw) : array
	{
		if (is_string($raw)) {
			return $raw !== '' ? [$raw] : [];
		}
		if (!is_array($raw)) {
			return [];
		}

		$result = [];
		foreach ($raw as $item) {
			if (is_string($item) && $item !== '') {
				$result[] = $item;
			}
		}

		return $result;
	}

	/**
	 * @param list<string>        $startGroups
	 * @param array<string, true> $visited
	 */
	private function evaluateGroupHierarchy(array $startGroups, string $requested, array &$visited) : ?bool
	{
		$currentLevel = [];
		foreach ($startGroups as $groupName) {
			if (!isset($visited[$groupName]) && isset($this->groups[$groupName])) {
				$visited[$groupName] = true;
				$currentLevel[] = $groupName;
			}
		}

		while ($currentLevel !== []) {
			$rules = [];
			$nextLevel = [];

			foreach ($currentLevel as $groupName) {
				$group = $this->groups[$groupName];
				foreach ($this->parseNodeList($group->getPermissions()) as $rule) {
					$rules[] = $rule;
				}
				foreach ($group->getParents() as $parentName) {
					if (!isset($visited[$parentName]) && isset($this->groups[$parentName])) {
						$visited[$parentName] = true;
						$nextLevel[] = $parentName;
					}
				}
			}

			$decision = $this->evaluateLevel($rules, $requested);
			if ($decision !== null) {
				return $decision;
			}

			$currentLevel = $nextLevel;
		}

		return null;
	}

	/**
	 * @param list<array{node: string, allowed: bool}> $rules
	 */
	private function collectAttachmentRules(PermissionAttachment $attachment, array &$rules) : void
	{
		foreach ($attachment->getPermissions() as $rawNode => $value) {
			$node = strtolower((string) $rawNode);
			if (str_starts_with($node, '-')) {
				$rules[] = ['node' => substr($node, 1), 'allowed' => !$value];
			} else {
				$rules[] = ['node' => $node, 'allowed' => $value];
			}
		}
	}

	/**
	 * @param list<string> $nodes
	 *
	 * @return list<array{node: string, allowed: bool}>
	 */
	private function parseNodeList(array $nodes) : array
	{
		$rules = [];
		foreach ($nodes as $node) {
			if (str_starts_with($node, '-')) {
				$rules[] = ['node' => substr($node, 1), 'allowed' => false];
			} else {
				$rules[] = ['node' => $node, 'allowed' => true];
			}
		}

		return $rules;
	}

	/**
	 * Evaluates a single precedence level: more specific matches beat wildcards,
	 * and negative rules beat positive rules at equal specificity.
	 *
	 * @param list<array{node: string, allowed: bool}> $rules
	 */
	private function evaluateLevel(array $rules, string $requested) : ?bool
	{
		$bestSpecificity = -1;
		$result = null;

		foreach ($rules as $rule) {
			$specificity = $this->matchSpecificity($rule['node'], $requested);
			if ($specificity === null) {
				continue;
			}

			if ($specificity > $bestSpecificity) {
				$bestSpecificity = $specificity;
				$result = $rule['allowed'];
			} elseif ($specificity === $bestSpecificity && !$rule['allowed']) {
				$result = false;
			}
		}

		return $result;
	}

	private function matchSpecificity(string $defined, string $requested) : ?int
	{
		if ($defined === '') {
			return null;
		}

		if ($defined === $requested) {
			return PHP_INT_MAX;
		}

		if ($defined === '*') {
			return 0;
		}

		if (str_ends_with($defined, '.*')) {
			$base = substr($defined, 0, -2);
			if ($base !== '' && str_starts_with($requested, $base . '.')) {
				return substr_count($base, '.') + 1;
			}
		}

		return null;
	}
}
