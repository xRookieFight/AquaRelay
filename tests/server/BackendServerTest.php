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

namespace aquarelay\server;

use aquarelay\network\TransportType;
use PHPUnit\Framework\TestCase;
use function explode;
use function fclose;
use function function_exists;
use function pack;
use function pcntl_fork;
use function pcntl_waitpid;
use function socket_bind;
use function socket_close;
use function socket_create;
use function socket_getsockname;
use function socket_recvfrom;
use function socket_select;
use function socket_sendto;
use function stream_socket_get_name;
use function stream_socket_server;
use function strlen;
use const AF_INET;
use const SOCK_DGRAM;
use const SOL_UDP;

/**
 * Tests for BackendServer UDP RakNet and NetherNet online probes.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class BackendServerTest extends TestCase
{
	public function testIsOnlineDetectsClosedUdpPort() : void
	{
		// Grab a free ephemeral port and close it immediately so nothing is listening on it.
		$sock = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
		self::assertNotFalse($sock);
		self::assertTrue(socket_bind($sock, '127.0.0.1', 0));
		socket_getsockname($sock, $addr, $port);
		socket_close($sock);

		$server = BackendServer::create('offline-udp', '127.0.0.1', $port, 1, TransportType::RAKNET);
		self::assertFalse($server->isOnline(1));
	}

	public function testIsOnlineDetectsNetherNetTcpListener() : void
	{
		$listener = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
		self::assertNotFalse($listener);

		try {
			$name = stream_socket_get_name($listener, false);
			self::assertIsString($name);
			[, $portStr] = explode(':', $name);
			$port = (int) $portStr;

			$online = BackendServer::create('nn-online', '127.0.0.1', $port, 1, TransportType::NETHERNET);
			self::assertTrue($online->isOnline(1));

			// Auto transport also succeeds when TCP signalling is up and UDP is refused.
			$auto = BackendServer::create('nn-auto', '127.0.0.1', $port, 1, null);
			self::assertTrue($auto->isOnline(1));
		} finally {
			fclose($listener);
		}
	}

	public function testIsOnlineDetectsRakNetUdpPong() : void
	{
		$responder = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
		self::assertNotFalse($responder);
		self::assertTrue(socket_bind($responder, '127.0.0.1', 0));
		socket_getsockname($responder, $addr, $port);

		$pid = function_exists('pcntl_fork') ? pcntl_fork() : -1;
		if ($pid === 0) {
			$read = [$responder];
			$write = $except = null;
			if (@socket_select($read, $write, $except, 2, 0) > 0) {
				$buf = '';
				$fromIp = '';
				$fromPort = 0;
				if (@socket_recvfrom($responder, $buf, 1024, 0, $fromIp, $fromPort) !== false) {
					$magic = "\x00\xff\xff\x00\xfe\xfe\xfe\xfe\xfd\xfd\xfd\xfd\x12\x34\x56\x78";
					$pong = pack('CJJ', 0x1c, 12345, 67890) . $magic . pack('n', 4) . 'MCPE';
					@socket_sendto($responder, $pong, strlen($pong), 0, $fromIp, $fromPort);
				}
			}
			socket_close($responder);
			exit(0);
		}

		socket_close($responder);
		if ($pid === -1) {
			self::markTestSkipped('pcntl_fork is unavailable');
		}

		try {
			$server = BackendServer::create('online-udp', '127.0.0.1', $port, 1, TransportType::RAKNET);
			self::assertTrue($server->isOnline(2));
		} finally {
			pcntl_waitpid($pid, $status);
		}
	}
}
