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

namespace aquarelay\event;

use function strtoupper;

/**
 * Execution order for event listeners from earliest (LOWEST) to latest (MONITOR).
 *
 * @author xRookieFight
 * @since 1.0.2
 */
enum EventPriority : int
{
	case LOWEST = 0;
	case LOW = 1;
	case NORMAL = 2;
	case HIGH = 3;
	case HIGHEST = 4;
	case MONITOR = 5;

	public static function fromName(string $name) : ?self
	{
		return match (strtoupper($name)) {
			'LOWEST' => self::LOWEST,
			'LOW' => self::LOW,
			'NORMAL' => self::NORMAL,
			'HIGH' => self::HIGH,
			'HIGHEST' => self::HIGHEST,
			'MONITOR' => self::MONITOR,
			default => null,
		};
	}
}
