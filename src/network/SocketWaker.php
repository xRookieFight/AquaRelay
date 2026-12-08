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

use pmmp\thread\ThreadSafe;
use function socket_bind;
use function socket_create;
use function socket_getsockname;
use function socket_recv;
use function socket_sendto;
use function socket_set_nonblock;
use const AF_INET;
use const SOCK_DGRAM;
use const SOL_UDP;

/**
 * Wakes up a thread that sleeps in socket_select(), which only a socket can do.
 */
final class SocketWaker extends ThreadSafe
{
	/** Only used by the thread that does the waking, static properties are not shared. */
	private static ?\Socket $sender = null;

	private ?int $port = null;
	private bool $pending = false;

	/**
	 * Called by the sleeping thread, which has to select the returned socket.
	 *
	 * @throws NetworkException
	 */
	public function createSocket() : \Socket
	{
		$socket = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
		if ($socket === false || !socket_bind($socket, '127.0.0.1') || !socket_getsockname($socket, $address, $port)) {
			throw new NetworkException('Failed to create the wake up socket');
		}
		socket_set_nonblock($socket);
		$this->port = $port;

		return $socket;
	}

	/**
	 * Called by the sleeping thread after it woke up. This has to happen before it reads its queue, so that everything
	 * queued later wakes it up again.
	 */
	public function reset(\Socket $socket, bool $readable) : void
	{
		if ($readable) {
			while (@socket_recv($socket, $ignored, 1, 0) !== false);
		}
		$this->pending = false;
	}

	public function wakeUp() : void
	{
		$port = $this->port;
		if ($port === null || $this->pending) {
			return;
		}
		$this->pending = true;

		if (self::$sender === null) {
			$socket = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
			if ($socket === false) {
				return;
			}
			self::$sender = $socket;
		}
		@socket_sendto(self::$sender, "\x00", 1, 0, '127.0.0.1', $port);
	}
}
