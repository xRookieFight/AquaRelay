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

namespace aquarelay\config\category;

use function array_is_list;
use function is_array;
use function is_string;
use function trim;

final class PermissionSettings
{
	/**
	 * @param array<string, mixed> $players
	 * @param array<string, mixed> $groups
	 */
	public function __construct(
		private array $players,
		private array $groups = [],
		private ?string $defaultGroup = null
	) {}

	/**
	 * Parses both the structured permissions format (default-group, groups, players)
	 * and the legacy flat player map under permissions.
	 *
	 * @param array<mixed> $data
	 */
	public static function fromArray(array $data) : self
	{
		$defaultGroup = null;
		if (isset($data['default-group']) && is_string($data['default-group'])) {
			$trimmed = trim($data['default-group']);
			$defaultGroup = $trimmed !== '' ? $trimmed : null;
		}

		$groups = [];
		$hasStructuredGroups = isset($data['groups']) && is_array($data['groups']) && ($data['groups'] === [] || !array_is_list($data['groups']));
		if ($hasStructuredGroups) {
			foreach ($data['groups'] as $groupName => $groupData) {
				$groups[(string) $groupName] = $groupData;
			}
		}

		$players = [];
		$hasStructuredPlayers = isset($data['players']) && is_array($data['players']) && ($data['players'] === [] || !array_is_list($data['players']));
		if ($hasStructuredPlayers) {
			foreach ($data['players'] as $key => $entry) {
				$players[(string) $key] = $entry;
			}
		}

		foreach ($data as $key => $value) {
			$strKey = (string) $key;
			if ($strKey === 'default-group' && (is_string($value) || $value === null)) {
				continue;
			}
			if ($strKey === 'groups' && $hasStructuredGroups) {
				continue;
			}
			if ($strKey === 'players' && $hasStructuredPlayers) {
				continue;
			}
			if (!isset($players[$strKey])) {
				$players[$strKey] = $value;
			}
		}

		return new self($players, $groups, $defaultGroup);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getPlayers() : array
	{
		return $this->players;
	}

	/**
	 * @param array<string, mixed> $players
	 */
	public function setPlayers(array $players) : void
	{
		$this->players = $players;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getGroups() : array
	{
		return $this->groups;
	}

	/**
	 * @param array<string, mixed> $groups
	 */
	public function setGroups(array $groups) : void
	{
		$this->groups = $groups;
	}

	public function getDefaultGroup() : ?string
	{
		return $this->defaultGroup;
	}

	public function setDefaultGroup(?string $defaultGroup) : void
	{
		$this->defaultGroup = $defaultGroup;
	}
}
