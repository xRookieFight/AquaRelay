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

namespace aquarelay\network;

use PHPUnit\Framework\TestCase;

/**
 * @author xRookieFight
 * @since 1.0.2
 */
final class PacketRateLimiterTest extends TestCase
{
	public function testAllowsBurstThenLimits() : void
	{
		$limiter = new PacketRateLimiter(10, 0.0);
		for ($i = 0; $i < 50; $i++) {
			self::assertTrue($limiter->consume(0.0));
		}

		self::assertFalse($limiter->consume(0.0));
	}

	public function testNeverRunsOutAtTheAllowedRate() : void
	{
		$limiter = new PacketRateLimiter(10, 0.0);
		for ($i = 1; $i <= 1000; $i++) {
			self::assertTrue($limiter->consume($i * 0.1));
		}
	}
}
