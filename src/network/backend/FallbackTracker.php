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

use function array_keys;

/**
 * Tracks recently failed backend servers for one player so fallback selection skips them during a cooldown window.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class FallbackTracker
{
	public const DEFAULT_COOLDOWN_SECONDS = 30.0;

	/** @var array<string, float> server name => expiry timestamp */
	private array $failedUntil = [];

	public function __construct(
		private readonly float $cooldownSeconds = self::DEFAULT_COOLDOWN_SECONDS
	) {}

	public function markFailed(string $serverName, float $now) : void
	{
		$this->failedUntil[$serverName] = $now + $this->cooldownSeconds;
	}

	public function clear(string $serverName) : void
	{
		unset($this->failedUntil[$serverName]);
	}

	public function clearAll() : void
	{
		$this->failedUntil = [];
	}

	public function isFailed(string $serverName, float $now) : bool
	{
		$this->prune($now);

		return isset($this->failedUntil[$serverName]);
	}

	/**
	 * @return list<string>
	 */
	public function getExcluded(float $now) : array
	{
		$this->prune($now);

		return array_keys($this->failedUntil);
	}

	private function prune(float $now) : void
	{
		foreach ($this->failedUntil as $serverName => $expiresAt) {
			if ($expiresAt <= $now) {
				unset($this->failedUntil[$serverName]);
			}
		}
	}
}
