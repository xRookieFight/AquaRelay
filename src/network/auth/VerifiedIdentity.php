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

namespace aquarelay\network\auth;

use Ramsey\Uuid\UuidInterface;

/**
 * Who a player is after all signatures of the login were checked.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final readonly class VerifiedIdentity
{
	/**
	 * @param string $xuid          empty if the player is not signed in to Xbox Live
	 * @param string $publicKey     base64 encoded key of the client
	 * @param bool   $authenticated whether Microsoft vouches for the name and XUID
	 */
	public function __construct(
		public string $username,
		public UuidInterface $uuid,
		public string $xuid,
		public string $publicKey,
		public bool $authenticated
	) {}
}
