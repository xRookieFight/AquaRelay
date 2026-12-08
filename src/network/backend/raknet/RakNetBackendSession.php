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

use aquarelay\network\raklib\RakLibInterface;
use raklib\client\ClientSocket;
use raklib\generic\DisconnectReason;
use raklib\generic\Session;
use raklib\protocol\ConnectionRequest;
use raklib\protocol\EncapsulatedPacket;
use raklib\protocol\MessageIdentifiers;
use raklib\protocol\NewIncomingConnection;
use raklib\protocol\Packet;
use raklib\protocol\PacketReliability;
use raklib\protocol\PacketSerializer;
use raklib\utils\InternetAddress;
use function array_fill;
use function ord;
use function substr;

/**
 * The reliable part of a RakNet connection to a backend, it starts once both sides agreed on an MTU.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class RakNetBackendSession extends Session
{
	/**
	 * @param \Closure() : void       $onOpen
	 * @param \Closure(string) : void $onPayload
	 * @param \Closure(string) : void $onClose
	 */
	public function __construct(
		\Logger $logger,
		private readonly ClientSocket $socket,
		int $clientId,
		int $mtu,
		private readonly \Closure $onOpen,
		private readonly \Closure $onPayload,
		private readonly \Closure $onClose
	) {
		parent::__construct($logger, $socket->getConnectAddress(), $clientId, $mtu);

		$request = new ConnectionRequest();
		$request->clientID = $clientId;
		$request->sendPingTime = $this->getRakNetTimeMS();
		$request->useSecurity = false;
		$this->queueConnectedPacket($request, PacketReliability::RELIABLE_ORDERED, 0, true);
	}

	public function sendPayload(string $payload) : void
	{
		$packet = new EncapsulatedPacket();
		$packet->reliability = PacketReliability::RELIABLE_ORDERED;
		$packet->orderChannel = 0;
		$packet->buffer = RakLibInterface::MCPE_RAKNET_PACKET_ID . $payload;
		$this->addEncapsulatedToQueue($packet, true);
	}

	protected function sendPacket(Packet $packet) : void
	{
		$out = new PacketSerializer();
		$packet->encode($out);
		$this->socket->writePacket($out->getBuffer());
	}

	protected function handleRakNetConnectionPacket(string $packet) : void
	{
		if ($packet === '' || ord($packet[0]) !== MessageIdentifiers::ID_CONNECTION_REQUEST_ACCEPTED) {
			return;
		}

		$reply = new NewIncomingConnection();
		$reply->address = new InternetAddress('127.0.0.1', $this->getAddress()->getPort(), 4); // ours can be a host name
		$reply->systemAddresses = array_fill(0, 10, new InternetAddress('127.0.0.1', 0, 4));
		$reply->sendPingTime = $reply->sendPongTime = $this->getRakNetTimeMS();
		$this->queueConnectedPacket($reply, PacketReliability::RELIABLE_ORDERED, 0, true);

		$this->state = self::STATE_CONNECTED;
		($this->onOpen)();
	}

	protected function onPacketReceive(string $packet) : void
	{
		if ($packet !== '' && $packet[0] === RakLibInterface::MCPE_RAKNET_PACKET_ID) {
			($this->onPayload)(substr($packet, 1));
		}
	}

	protected function onDisconnect(int $reason) : void
	{
		// this is what RakLib calls it when the other side hangs up
		($this->onClose)($reason === DisconnectReason::CLIENT_DISCONNECT ? 'The server closed the connection' : DisconnectReason::toString($reason));
	}

	protected function onPacketAck(int $identifierACK) : void {}

	protected function onPingMeasure(int $pingMS) : void {}
}
