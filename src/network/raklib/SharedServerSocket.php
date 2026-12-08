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

namespace aquarelay\network\raklib;

use raklib\generic\Socket;
use raklib\generic\SocketException;
use raklib\server\ServerSocket;
use raklib\utils\InternetAddress;
use function defined;
use function socket_bind;
use function socket_last_error;
use function socket_set_option;
use function socket_strerror;
use function trim;
use const PHP_OS_FAMILY;
use const SO_REUSEPORT;
use const SOL_SOCKET;

/**
 * Several of these can listen on the same port. Linux spreads the clients over them, all packets of one client always
 * arrive at the same socket.
 */
final class SharedServerSocket extends ServerSocket
{
	private const BUFFER_SIZE = 8 * 1024 * 1024;

	/**
	 * @throws SocketException
	 */
	public function __construct(private readonly InternetAddress $address)
	{
		// the parent binds right away, the option has to be there before that
		Socket::__construct($address->getVersion() === 6);

		socket_set_option($this->socket, SOL_SOCKET, SO_REUSEPORT, 1);
		if (!@socket_bind($this->socket, $address->getIp(), $address->getPort())) {
			$error = socket_last_error($this->socket);
			throw new SocketException("Failed to bind to $address: " . trim(socket_strerror($error)), $error);
		}
		$this->setSendBuffer(self::BUFFER_SIZE)->setRecvBuffer(self::BUFFER_SIZE);
	}

	/**
	 * Other systems have the option too, but send everything to one of the sockets.
	 */
	public static function isSupported() : bool
	{
		return PHP_OS_FAMILY === 'Linux' && defined('SO_REUSEPORT');
	}

	public function getBindAddress() : InternetAddress
	{
		return $this->address;
	}
}
