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

use function array_map;
use function array_values;
use function strtolower;

/**
 * Defines a permission group with its own permission nodes and inherited parent groups.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final readonly class PermissionGroup
{
	public string $name;
	/** @var list<string> */
	public array $permissions;
	/** @var list<string> */
	public array $parents;

	/**
	 * @param list<string> $permissions
	 * @param list<string> $parents
	 */
	public function __construct(
		string $name,
		array $permissions = [],
		array $parents = []
	) {
		$this->name = strtolower($name);
		$this->permissions = array_values(array_map('strtolower', $permissions));
		$this->parents = array_values(array_map('strtolower', $parents));
	}

	public function getName() : string
	{
		return $this->name;
	}

	/**
	 * @return list<string>
	 */
	public function getPermissions() : array
	{
		return $this->permissions;
	}

	/**
	 * @return list<string>
	 */
	public function getParents() : array
	{
		return $this->parents;
	}
}
