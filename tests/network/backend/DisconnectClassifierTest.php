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
 * Tests for DisconnectClassifier shutdown versus kick discrimination.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class DisconnectClassifierTest extends TestCase
{
	public function testExplicitShutdownReasonCodes() : void
	{
		self::assertTrue(DisconnectClassifier::isShutdown(68, 'Anything'));
		self::assertTrue(DisconnectClassifier::isShutdown(106, 'Shutting down'));
		self::assertTrue(DisconnectClassifier::isShutdown(51, null));
		self::assertTrue(DisconnectClassifier::isShutdown(140, 'Host gone'));
	}

	public function testExplicitKickReasonCodes() : void
	{
		self::assertFalse(DisconnectClassifier::isShutdown(55, 'Server closed'));
		self::assertFalse(DisconnectClassifier::isShutdown(56, 'Exploit'));
		self::assertFalse(DisconnectClassifier::isShutdown(57, 'Idle'));
		self::assertFalse(DisconnectClassifier::isShutdown(135, 'Banned'));
		self::assertFalse(DisconnectClassifier::isShutdown(25, 'Server is full'));
		self::assertFalse(DisconnectClassifier::isShutdown(8, 'Version mismatch'));
	}

	public function testUnknownReasonCodeWithShutdownMessages() : void
	{
		self::assertTrue(DisconnectClassifier::isShutdown(0, 'Server closed'));
		self::assertTrue(DisconnectClassifier::isShutdown(0, '§cServer closed'));
		self::assertTrue(DisconnectClassifier::isShutdown(0, 'Server is shutting down'));
		self::assertTrue(DisconnectClassifier::isShutdown(0, 'Server restarting for maintenance'));
		self::assertTrue(DisconnectClassifier::isShutdown(0, '%disconnectScreen.closed'));
		self::assertTrue(DisconnectClassifier::isShutdown(0, '%disconnectScreen.serverShutdown'));
		self::assertTrue(DisconnectClassifier::isShutdown(0, 'disconnect.closed'));
		self::assertTrue(DisconnectClassifier::isShutdown(0, ''));
		self::assertTrue(DisconnectClassifier::isShutdown(0, null));
	}

	public function testUnknownReasonCodeWithKickAndBanMessages() : void
	{
		self::assertFalse(DisconnectClassifier::isShutdown(0, 'Kicked by admin.'));
		self::assertFalse(DisconnectClassifier::isShutdown(0, 'Kicked by admin. Reason: breaking rules'));
		self::assertFalse(DisconnectClassifier::isShutdown(0, 'You are banned from this server'));
		self::assertFalse(DisconnectClassifier::isShutdown(0, 'Server is white-listed'));
		self::assertFalse(DisconnectClassifier::isShutdown(0, 'Server is full'));
		self::assertFalse(DisconnectClassifier::isShutdown(0, 'Flying is not enabled on this server'));
	}
}
