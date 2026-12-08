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

namespace aquarelay\network\backend;

use PHPUnit\Framework\TestCase;

/**
 * Tests for RetryPolicy attempt bounds, skip flag, and timeout conversions.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class RetryPolicyTest extends TestCase
{
	public function testRetryDecisionsAndSkipFlag() : void
	{
		$policy = new RetryPolicy(3, 8, 15);

		self::assertSame(3, $policy->getMaxAttempts());
		self::assertSame(8, $policy->getTimeoutSeconds());
		self::assertSame(160, $policy->getTimeoutTicks());
		self::assertSame(15, $policy->getRetryDelayTicks());

		self::assertTrue($policy->shouldRetry(1));
		self::assertTrue($policy->shouldRetry(2));
		self::assertFalse($policy->shouldRetry(3));
		self::assertFalse($policy->shouldRetry(4));
		self::assertFalse($policy->shouldRetry(1, true));
	}

	public function testClampsNonPositiveConfigValues() : void
	{
		$policy = new RetryPolicy(0, -5, 0);

		self::assertSame(1, $policy->getMaxAttempts());
		self::assertSame(1, $policy->getTimeoutSeconds());
		self::assertSame(20, $policy->getTimeoutTicks());
		self::assertSame(1, $policy->getRetryDelayTicks());
		self::assertFalse($policy->shouldRetry(1));
	}
}
