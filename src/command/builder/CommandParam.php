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

/**
 * Describes one typed parameter in a command overload.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final readonly class CommandParam
{
	/** @var list<string> */
	public array $enumValues;

	/**
	 * @param list<string> $enumValues
	 */
	public function __construct(
		public string $name,
		public CommandParamType $type,
		public bool $optional = false,
		array $enumValues = [],
		public ?string $enumName = null
	) {
		$this->enumValues = array_values($enumValues);
	}

	public static function string(string $name, bool $optional = false) : self
	{
		return new self($name, CommandParamType::STRING, $optional);
	}

	public static function int(string $name, bool $optional = false) : self
	{
		return new self($name, CommandParamType::INT, $optional);
	}

	public static function float(string $name, bool $optional = false) : self
	{
		return new self($name, CommandParamType::FLOAT, $optional);
	}

	public static function bool(string $name, bool $optional = false) : self
	{
		return new self($name, CommandParamType::BOOL, $optional);
	}

	/**
	 * @param list<string> $values
	 */
	public static function enum(string $name, array $values, bool $optional = false, ?string $enumName = null) : self
	{
		return new self($name, CommandParamType::ENUM, $optional, $values, $enumName);
	}

	public static function server(string $name, bool $optional = false) : self
	{
		return new self($name, CommandParamType::SERVER, $optional);
	}

	public static function player(string $name, bool $optional = false) : self
	{
		return new self($name, CommandParamType::PLAYER, $optional);
	}

	public static function rawText(string $name, bool $optional = false) : self
	{
		return new self($name, CommandParamType::RAW_TEXT, $optional);
	}
}
