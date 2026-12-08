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

use function in_array;
use function preg_replace;
use function str_contains;
use function strtolower;
use function trim;

/**
 * Distinguishes a backend shutdown or restart from an intentional player kick such as /kick or a ban.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class DisconnectClassifier
{
	/** Bedrock DisconnectReason protocol codes that represent a server shutdown or host drop. */
	private const SHUTDOWN_REASON_CODES = [
		51,  // HOST_SUSPENDED
		68,  // SHUTDOWN
		106, // INTERNAL_REQUEST_SERVER_SHUTDOWN
		140, // HOST_DISCONNECTED
	];

	private const SHUTDOWN_KEYS = [
		'disconnect.closed',
		'disconnectscreen.closed',
		'%disconnectscreen.closed',
		'disconnectscreen.servershutdown',
		'%disconnectscreen.servershutdown',
	];

	private const SHUTDOWN_PHRASES = [
		'server closed',
		'server is closed',
		'server shutting down',
		'server is shutting down',
		'server stopping',
		'server is stopping',
		'server restarting',
		'server is restarting',
		'proxy is shutting down',
	];

	private function __construct() {}

	/**
	 * Returns true when the disconnect packet indicates a backend shutdown rather than a kick or ban.
	 */
	public static function isShutdown(int $reason, ?string $message) : bool
	{
		if (in_array($reason, self::SHUTDOWN_REASON_CODES, true)) {
			return true;
		}

		// Any other non-zero Bedrock reason code is an explicit rejection or kick (e.g. KICKED, DENY_LISTED, SERVER_FULL).
		if ($reason !== 0) {
			return false;
		}

		if ($message === null) {
			return true;
		}

		$clean = strtolower(trim((string) preg_replace('/§./u', '', $message)));
		if ($clean === '') {
			return true;
		}

		if (in_array($clean, self::SHUTDOWN_KEYS, true)) {
			return true;
		}

		foreach (self::SHUTDOWN_PHRASES as $phrase) {
			if (str_contains($clean, $phrase)) {
				return true;
			}
		}

		return false;
	}
}
