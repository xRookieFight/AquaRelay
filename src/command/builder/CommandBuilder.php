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

namespace aquarelay\command\builder;

use function array_values;

class CommandBuilder {

	/** @var list<list<CommandParam>> */
	private array $overloads = [];

	/**
	 * @param string[]                 $aliases
	 * @param string|string[]|null     $permission
	 * @param list<list<CommandParam>> $overloads
	 */
	public function __construct(
		private readonly string $name,
		private readonly string $description = "",
		private readonly string $usage = "",
		private readonly array $aliases = [],
		private readonly string|array|null $permission = null,
		array $overloads = []
	) {
		foreach ($overloads as $overload) {
			$this->overloads[] = array_values($overload);
		}
	}

	public function getName() : string { return $this->name; }
	public function getDescription() : string { return $this->description; }
	public function getUsage() : string { return $this->usage; }
	public function getAliases() : array { return $this->aliases; }
	public function getPermission() : string|array|null { return $this->permission; }

	/**
	 * Adds a parameter to the first overload, creating it if needed.
	 */
	public function addParameter(CommandParam $param) : self
	{
		if ($this->overloads === []) {
			$this->overloads[] = [$param];
		} else {
			$this->overloads[0][] = $param;
		}
		return $this;
	}

	/**
	 * Appends a full overload definition (call with no arguments for a zero parameter overload).
	 */
	public function addOverload(CommandParam ...$params) : self
	{
		$this->overloads[] = array_values($params);
		return $this;
	}

	/**
	 * @return list<list<CommandParam>>
	 */
	public function getOverloads() : array
	{
		return $this->overloads;
	}
}
