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

use function min;

/**
 * Limits the average number of packets per second. A client that lagged sends everything at once afterwards, so
 * a few seconds worth of packets may come in a single burst.
 */
final class PacketRateLimiter
{
	private const BURST_SECONDS = 5;

	private float $budget;

	public function __construct(
		private readonly int $packetsPerSecond,
		private float $lastRefill
	) {
		$this->budget = $packetsPerSecond * self::BURST_SECONDS;
	}

	/**
	 * Counts packets, returns false if there are too many.
	 */
	public function consume(float $now, int $packets = 1) : bool
	{
		$this->budget = min($this->packetsPerSecond * self::BURST_SECONDS, $this->budget + ($now - $this->lastRefill) * $this->packetsPerSecond);
		$this->lastRefill = $now;

		$this->budget -= $packets;

		return $this->budget >= 0;
	}
}
