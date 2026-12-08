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
 * Tests for FallbackTracker exclusion windows and BackendMessage serialization.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class FallbackTrackerTest extends TestCase
{
	public function testMarksExcludesExpiresAndClearsFailedServers() : void
	{
		$tracker = new FallbackTracker(10.0);

		$tracker->markFailed('lobby-1', 100.0);
		$tracker->markFailed('lobby-2', 105.0);

		self::assertTrue($tracker->isFailed('lobby-1', 109.0));
		self::assertSame(['lobby-1', 'lobby-2'], $tracker->getExcluded(109.0));

		// lobby-1 expires at 110.0 while lobby-2 remains excluded until 115.0
		self::assertFalse($tracker->isFailed('lobby-1', 110.0));
		self::assertSame(['lobby-2'], $tracker->getExcluded(110.0));

		$tracker->clear('lobby-2');
		self::assertSame([], $tracker->getExcluded(111.0));
	}

	public function testBackendMessageRoundTripWithIpv4AndIpv6() : void
	{
		$ipv4 = BackendMessage::connect(42, '127.0.0.1', 19133);
		$decoded4 = BackendMessage::decode($ipv4->encode());
		self::assertSame(BackendMessage::OPEN, $decoded4->type);
		self::assertSame(42, $decoded4->connectionId);
		self::assertSame(['127.0.0.1', 19133], $decoded4->getAddress());

		$ipv6 = BackendMessage::connect(99, '2001:db8::1', 29135);
		$decoded6 = BackendMessage::decode($ipv6->encode());
		self::assertSame(99, $decoded6->connectionId);
		self::assertSame(['2001:db8::1', 29135], $decoded6->getAddress());

		$packet = new BackendMessage(BackendMessage::PACKET, 7, "\x00\xfe\xffbinary");
		$decodedPacket = BackendMessage::decode($packet->encode());
		self::assertSame(BackendMessage::PACKET, $decodedPacket->type);
		self::assertSame(7, $decodedPacket->connectionId);
		self::assertSame("\x00\xfe\xffbinary", $decodedPacket->data);
	}
}
