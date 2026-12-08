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

use function max;

/**
 * Decides whether a failed backend connection attempt should be retried and how long each attempt may take.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final readonly class RetryPolicy
{
	public const DEFAULT_RETRY_DELAY_TICKS = 10;
	private const TICKS_PER_SECOND = 20;

	private int $maxAttempts;
	private int $timeoutSeconds;
	private int $retryDelayTicks;

	public function __construct(
		int $maxAttempts,
		int $timeoutSeconds,
		int $retryDelayTicks = self::DEFAULT_RETRY_DELAY_TICKS
	) {
		$this->maxAttempts = max(1, $maxAttempts);
		$this->timeoutSeconds = max(1, $timeoutSeconds);
		$this->retryDelayTicks = max(1, $retryDelayTicks);
	}

	public function getMaxAttempts() : int
	{
		return $this->maxAttempts;
	}

	public function getTimeoutSeconds() : int
	{
		return $this->timeoutSeconds;
	}

	public function getTimeoutTicks() : int
	{
		return $this->timeoutSeconds * self::TICKS_PER_SECOND;
	}

	public function getRetryDelayTicks() : int
	{
		return $this->retryDelayTicks;
	}

	public function shouldRetry(int $attemptsMade, bool $skipRetry = false) : bool
	{
		return !$skipRetry && $attemptsMade < $this->maxAttempts;
	}
}
