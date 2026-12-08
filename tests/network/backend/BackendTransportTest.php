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
use pocketmine\snooze\SleeperHandler;
use pocketmine\snooze\SleeperHandlerEntry;

/**
 * Tests for BackendTransport configuration flags.
 *
 * @author xRookieFight
 * @since 1.1.0
 */
final class BackendTransportTest extends TestCase
{
	public function testEncryptsGamePacketsDefaultsToTrueAndCanBeDisabled() : void
	{
		$sleeper = new SleeperHandler();
		$factory = static function (SleeperHandlerEntry $entry) : BackendThread {
			throw new \LogicException('Thread should not be started');
		};

		$defaultTransport = new BackendTransport($sleeper, $factory);
		self::assertTrue($defaultTransport->encryptsGamePackets());

		$unencryptedTransport = new BackendTransport($sleeper, $factory, null, encryptsGamePackets: false);
		self::assertFalse($unencryptedTransport->encryptsGamePackets());
	}
}
