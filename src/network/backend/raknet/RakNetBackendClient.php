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

namespace aquarelay\network\backend\raknet;

use aquarelay\network\NetworkException;
use aquarelay\network\raklib\RakLibInterface;
use raklib\client\ClientSocket;
use raklib\generic\DisconnectReason;
use raklib\generic\SocketException;
use raklib\protocol\ACK;
use raklib\protocol\Datagram;
use raklib\protocol\MessageIdentifiers;
use raklib\protocol\NACK;
use raklib\protocol\OpenConnectionReply1;
use raklib\protocol\OpenConnectionReply2;
use raklib\protocol\OpenConnectionRequest1;
use raklib\protocol\OpenConnectionRequest2;
use raklib\protocol\Packet;
use raklib\protocol\PacketSerializer;
use raklib\utils\InternetAddress;
use function count;
use function intdiv;
use function microtime;
use function min;
use function ord;
use function random_int;
use function str_contains;
use function trim;
use const PHP_INT_MAX;
use const SOCKET_ECONNREFUSED;

/**
 * One RakNet connection to a backend. Requests are repeated with smaller and smaller MTUs until the backend answers,
 * packets get lost and some networks drop the big ones silently.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class RakNetBackendClient
{
	private const MTU_SIZES = [1492, 1200, 576];
	private const TRIES_PER_MTU = 4;
	private const RETRY_INTERVAL = 0.5;
	private const CONNECT_TIMEOUT = 10.0;
	/** A server that is just restarting refuses a few requests too. */
	private const MAX_REFUSALS = 3;
	private const UDP_OVERHEAD = 28;

	private readonly ClientSocket $socket;
	private readonly int $clientId;
	private readonly float $connectDeadline;
	private ?RakNetBackendSession $session = null;
	private ?OpenConnectionReply1 $reply1 = null;
	private int $tries = 0;
	private int $refusals = 0;
	private float $nextTry = 0.0;
	private bool $closed = false;

	/**
	 * @param \Closure() : void       $onOpen
	 * @param \Closure(string) : void $onPayload
	 *
	 * @throws SocketException
	 */
	public function __construct(
		private readonly \Logger $logger,
		string $host,
		int $port,
		private readonly \Closure $onOpen,
		private readonly \Closure $onPayload,
		float $connectTimeout = self::CONNECT_TIMEOUT
	) {
		$host = trim($host, '[]');
		$this->socket = new ClientSocket(new InternetAddress($host, $port, str_contains($host, ':') ? 6 : 4));
		$this->socket->setBlocking(false);
		$this->clientId = random_int(1, PHP_INT_MAX);
		$this->connectDeadline = microtime(true) + $connectTimeout;
	}

	public function getSocket() : \Socket
	{
		return $this->socket->getSocket();
	}

	/**
	 * Returns false once there is nothing left to do and the client can be thrown away.
	 *
	 * @throws \Exception if the connection failed
	 */
	public function tick() : bool
	{
		$this->read();

		$now = microtime(true);
		if ($this->session === null) {
			if ($this->closed) {
				return false;
			}
			$this->dial($now);

			return true;
		}

		if (!$this->closed && $this->session->isTemporary() && $now >= $this->connectDeadline) {
			throw new NetworkException('The server did not answer');
		}
		$this->session->update($now);

		return !$this->session->isFullyDisconnected();
	}

	public function sendPayload(string $payload) : void
	{
		if (!$this->closed) {
			$this->session?->sendPayload($payload);
		}
	}

	/**
	 * Hangs up. The client still has to be ticked so that the backend hears about it.
	 */
	public function disconnect() : void
	{
		$this->closed = true;
		$this->session?->initiateDisconnect(DisconnectReason::CLIENT_DISCONNECT);
	}

	public function destroy() : void
	{
		$this->closed = true;
		$this->socket->close();
	}

	private function read() : void
	{
		for (;;) {
			try {
				$buffer = $this->socket->readPacket();
			} catch (SocketException $e) {
				$this->handleSocketError($e);
				continue;
			}
			if ($buffer === null) {
				return;
			}
			if ($buffer !== '') {
				$this->handleDatagram($buffer);
			}
		}
	}

	/**
	 * @throws SocketException
	 */
	private function handleSocketError(SocketException $e) : void
	{
		if ($this->session !== null || $e->getCode() !== SOCKET_ECONNREFUSED || ++$this->refusals >= self::MAX_REFUSALS) {
			throw $e;
		}
	}

	private function handleDatagram(string $buffer) : void
	{
		$id = ord($buffer[0]);
		$in = new PacketSerializer($buffer);

		if (($id & Datagram::BITFLAG_VALID) !== 0) {
			$packet = match (true) {
				($id & Datagram::BITFLAG_ACK) !== 0 => new ACK(),
				($id & Datagram::BITFLAG_NAK) !== 0 => new NACK(),
				default => new Datagram()
			};
			if ($this->session !== null) {
				$packet->decode($in);
				$this->session->handlePacket($packet);
			}

			return;
		}
		if ($this->session !== null) {
			return;
		}

		if ($id === MessageIdentifiers::ID_OPEN_CONNECTION_REPLY_1 && $this->reply1 === null) {
			$this->reply1 = new OpenConnectionReply1();
			$this->reply1->decode($in);
			$this->reply1->mtuSize = min($this->getMtu(), $this->reply1->mtuSize);
			$this->nextTry = 0.0;
		} elseif ($id === MessageIdentifiers::ID_OPEN_CONNECTION_REPLY_2 && $this->reply1 !== null) {
			$reply2 = new OpenConnectionReply2();
			$reply2->decode($in);
			$this->session = new RakNetBackendSession(
				$this->logger,
				$this->socket,
				$this->clientId,
				min($this->reply1->mtuSize, $reply2->mtuSize),
				$this->onOpen,
				$this->onPayload,
				function (string $reason) : void {
					if (!$this->closed) {
						throw new NetworkException($reason);
					}
				}
			);
		} elseif ($id === MessageIdentifiers::ID_INCOMPATIBLE_PROTOCOL_VERSION) {
			throw new NetworkException('The server speaks another RakNet version');
		} elseif ($id === MessageIdentifiers::ID_NO_FREE_INCOMING_CONNECTIONS) {
			throw new NetworkException('The server accepts no more connections');
		}
	}

	private function getMtu() : int
	{
		return self::MTU_SIZES[min(intdiv($this->tries - 1, self::TRIES_PER_MTU), count(self::MTU_SIZES) - 1)];
	}

	/**
	 * @throws NetworkException if the backend doesn't answer
	 */
	private function dial(float $now) : void
	{
		if ($now >= $this->connectDeadline) {
			throw new NetworkException('The server did not answer');
		}
		if ($now < $this->nextTry) {
			return;
		}
		$this->nextTry = $now + self::RETRY_INTERVAL;

		if ($this->reply1 === null) {
			++$this->tries;
			$request = new OpenConnectionRequest1();
			$request->protocol = RakLibInterface::RAKNET_PROTOCOL_VERSION;
			$request->mtuSize = $this->getMtu() - self::UDP_OVERHEAD;
		} else {
			$request = new OpenConnectionRequest2();
			$request->clientID = $this->clientId;
			$request->serverAddress = new InternetAddress('127.0.0.1', $this->socket->getConnectAddress()->getPort(), 4);
			$request->mtuSize = $this->reply1->mtuSize;
			$request->cookie = $this->reply1->cookie;
		}
		$this->sendOffline($request);
	}

	private function sendOffline(Packet $packet) : void
	{
		$out = new PacketSerializer();
		$packet->encode($out);
		try {
			$this->socket->writePacket($out->getBuffer());
		} catch (SocketException $e) {
			$this->handleSocketError($e);
		}
	}
}
