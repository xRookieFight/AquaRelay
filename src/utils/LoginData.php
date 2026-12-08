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

namespace aquarelay\utils;

use Ramsey\Uuid\UuidInterface;

class LoginData
{
	public function __construct(
		public readonly string $username,
		public readonly UuidInterface $uuid,
		public readonly string $xuid,
		public readonly array $chainData,   // JWT Chain
		public readonly string $clientData, // JWT Client
		public readonly int $protocolVersion,
		public int $clientSubId = 0,
		public readonly string $publicKey = '',
		public readonly bool $authenticated = false, // whether the name and XUID come from Xbox Live
		public readonly string $serverAddress = ''   // untrusted hostname the client reported joining
	) {}
}
