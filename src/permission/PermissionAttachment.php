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

use function strtolower;

final class PermissionAttachment
{
	/** @var array<string, bool> */
	private array $permissions = [];

	public function setPermission(string $permission, bool $value = true) : void
	{
		$this->permissions[strtolower($permission)] = $value;
	}

	public function unsetPermission(string $permission) : void
	{
		unset($this->permissions[strtolower($permission)]);
	}

	/**
	 * @return array<string, bool>
	 */
	public function getPermissions() : array
	{
		return $this->permissions;
	}
}
