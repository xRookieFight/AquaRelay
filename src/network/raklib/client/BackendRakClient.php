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

namespace aquarelay\network\raklib\client;

use aquarelay\lang\TranslationFactory;
use aquarelay\network\BackendClient;
use aquarelay\network\BackendHandshakeTrait;
use aquarelay\network\raklib\RakLibInterface;
use aquarelay\player\Player;
use raklib\client\ClientSocket;
use raklib\generic\DisconnectReason;
use raklib\generic\Session;
use raklib\generic\SocketException;
use raklib\protocol\ACK;
use raklib\protocol\ConnectionRequest;
use raklib\protocol\Datagram;
use raklib\protocol\EncapsulatedPacket;
use raklib\protocol\MessageIdentifiers;
use raklib\protocol\NACK;
use raklib\protocol\NewIncomingConnection;
use raklib\protocol\OpenConnectionReply1;
use raklib\protocol\OpenConnectionReply2;
use raklib\protocol\OpenConnectionRequest1;
use raklib\protocol\OpenConnectionRequest2;
use raklib\protocol\Packet;
use raklib\protocol\PacketReliability;
use raklib\protocol\PacketSerializer;
use raklib\protocol\UnconnectedPing;
use raklib\utils\InternetAddress;
use Ramsey\Uuid\Uuid;
use function microtime;
use function min;
use function ord;
use function random_int;
use function substr;
use const PHP_INT_MAX;

final class BackendRakClient extends Session implements BackendClient
{
	use BackendHandshakeTrait;

	private const ID_ACK = 0xC0;

	private const ID_USER_PACKET_ENUM = 0x80;

	private const DEFAULT_MTU = 1492;

	private ClientSocket $socket;

	private int $mtu = self::DEFAULT_MTU;

	private ?int $rakCookie = null;

	public function __construct(
		InternetAddress $address,
		Player $player
	) {
		$this->player = $player;
		$clientId = random_int(1, PHP_INT_MAX);
		parent::__construct(
			$player->getNetworkSession()->getLogger(),
			$address,
			$clientId,
			$this->mtu
		);
		$this->socket = new ClientSocket($address);
		$this->socket->setBlocking(false);
	}

	public function connect() : void
	{
		$this->sendUnconnectedPing();
	}

	public function tick() : void
	{
		if ($this->closed) {
			return;
		}

		try {
			// a transfer sent by the backend closes us while we are still reading
			while (!$this->isClosed() && ($buf = $this->socket->readPacket()) !== null) {
				$pid = ord($buf[0]);

				if ($pid < self::ID_USER_PACKET_ENUM) {
					$this->handleInternalPacket($buf);
				} else {
					$s = new PacketSerializer($buf);
					$pk = match ($pid) {
						self::ID_ACK => new ACK(),
						0xA0 => new NACK(), // ID_NACK
						default => new Datagram(),
					};
					$pk->decode($s);
					$this->handlePacket($pk);
				}
			}
			if (!$this->isClosed()) {
				$this->update(microtime(true));
			}
		} catch (SocketException $e) {
			$this->getLogger()->debug("Backend packet reading error: " . $e->getMessage());
			$this->player->disconnect(TranslationFactory::translate("proxy.backend.read_error", [Uuid::uuid4()->toString()]));

			$this->getLogger()->warning("Backend '{$this->player->getBackendServer()?->getName()}' down, redirecting to fallback");
			$this->player->tryFallbackOrDisconnect();
		} catch (\Throwable $e) {
			$this->getLogger()->logException($e);
		}
	}

	private function isClosed() : bool
	{
		return $this->closed;
	}

	public function close() : void
	{
		if ($this->closed) {
			return;
		}
		$this->closed = true;
		$this->socket->close();
	}

	public function disconnect() : void
	{
		$this->initiateDisconnect(DisconnectReason::CLIENT_DISCONNECT);
	}

	protected function sendPacket(Packet $packet) : void
	{
		$this->sendRaw($packet);
	}

	protected function onPacketAck(int $identifierACK) : void
	{
	}

	protected function onDisconnect(int $reason) : void
	{
		if ($this->closed) {
			return;
		}
		$this->close();

		if ($this->connState !== ConnectionState::LOGGED_IN) {
			$this->getLogger()->warning("Backend '{$this->player->getBackendServer()?->getName()}' disconnected during handshake (reason $reason)");
			$this->player->tryFallbackOrDisconnect();
		}
	}

	protected function handleRakNetConnectionPacket(string $packet) : void
	{
		$id = ord($packet[0]);
		if ($id === MessageIdentifiers::ID_CONNECTION_REQUEST_ACCEPTED && $this->connState === ConnectionState::CONNECTING_3) {
			$this->connState = ConnectionState::CONNECTED;
			$this->state = self::STATE_CONNECTED;

			$this->sendNewIncomingConnection();
			$this->startGameHandshake();
		}
	}

	protected function onPacketReceive(string $packet) : void
	{
		if ($packet === "" || $packet[0] !== RakLibInterface::MCPE_RAKNET_PACKET_ID) {
			return;
		}

		$this->handleGamePayload(substr($packet, 1));
	}

	protected function sendGamePayload(string $payload) : void
	{
		$this->sendEncapsulatedRaw(RakLibInterface::MCPE_RAKNET_PACKET_ID . $payload, PacketReliability::RELIABLE_ORDERED);
	}

	protected function onPingMeasure(int $pingMS) : void
	{
		$this->player->getNetworkSession()->setPing($pingMS);
	}

	private function handleInternalPacket(string $buf) : void
	{
		$s = new PacketSerializer($buf);
		$pid = ord($buf[0]);

		match ($pid) {
			MessageIdentifiers::ID_OPEN_CONNECTION_REPLY_1 => $this->handleOpenConnectionReply1($s),
			MessageIdentifiers::ID_OPEN_CONNECTION_REPLY_2 => $this->handleOpenConnectionReply2($s),
			default => null,
		};
	}

	private function handleOpenConnectionReply1(PacketSerializer $s) : void
	{
		$pk = new OpenConnectionReply1();
		$pk->decode($s);
		$this->mtu = min($this->mtu, $pk->mtuSize);
		$this->rakCookie = $pk->cookie;
		$this->sendRequest2();
	}

	private function handleOpenConnectionReply2(PacketSerializer $s) : void
	{
		$pk = new OpenConnectionReply2();
		$pk->decode($s);
		$this->mtu = $pk->mtuSize;
		$this->sendConnectionRequest();
	}

	protected function sendUnconnectedPing() : void
	{
		$pk = new UnconnectedPing();
		$pk->sendPingTime = (int) (microtime(true) * 1000);
		$pk->clientId = $this->getID();
		$this->sendRawPacket($pk);
		$this->sendRequest1();
	}

	private function sendRequest1() : void
	{
		$pk = new OpenConnectionRequest1();
		$pk->protocol = RakLibInterface::RAKNET_PROTOCOL_VERSION;
		$pk->mtuSize = $this->mtu;
		$this->sendRawPacket($pk);
		$this->connState = ConnectionState::CONNECTING_1;
	}

	private function sendRequest2() : void
	{
		$packet = new OpenConnectionRequest2();
		$packet->clientID = $this->getID();
		$packet->serverAddress = new InternetAddress("127.0.0.1", $this->getAddress()->getPort(), 4);
		$packet->mtuSize = $this->mtu;

		if ($this->rakCookie !== null) {
			$packet->cookie = $this->rakCookie;
		}

		$this->sendRawPacket($packet);
		$this->connState = ConnectionState::CONNECTING_2;
	}

	private function sendNewIncomingConnection() : void
	{
		$address = $this->player->getServer()->getAddress();
		if (empty($address) || $address === "0.0.0.0") {
			$address = "127.0.0.1";
		}

		$port = $this->player->getServer()->getPort();

		$packet = new NewIncomingConnection();
		$packet->address = new InternetAddress($address, $port, 4);

		$internalAddr = new InternetAddress("127.0.0.1", 0, 4);
		$packet->systemAddresses = [];
		for ($i = 0; $i < 10; ++$i) {
			$packet->systemAddresses[] = $internalAddr;
		}

		$ping = (int) (microtime(true) * 1000);
		$packet->sendPingTime = $ping;
		$packet->sendPongTime = $ping;

		$this->sendEncapsulated($packet);
	}

	private function sendConnectionRequest() : void
	{
		$pk = new ConnectionRequest();
		$pk->clientID = $this->getID();
		$pk->sendPingTime = (int) (microtime(true) * 1000);
		$pk->useSecurity = false;
		$this->sendEncapsulated($pk, PacketReliability::RELIABLE_ORDERED, 0, true);
		$this->connState = ConnectionState::CONNECTING_3;
	}

	private function sendEncapsulated(Packet $packet, int $reliability = PacketReliability::RELIABLE, int $orderChannel = 0, bool $immediate = false) : void
	{
		$s = new PacketSerializer();
		$packet->encode($s);
		$this->sendEncapsulatedRaw($s->getBuffer(), $reliability, $orderChannel, $immediate);
	}

	private function sendEncapsulatedRaw(string $payload, int $reliability = PacketReliability::RELIABLE, int $orderChannel = 0, bool $immediate = false) : void
	{
		$encapsulated = new EncapsulatedPacket();
		$encapsulated->reliability = $reliability;
		$encapsulated->orderChannel = $orderChannel;
		$encapsulated->buffer = $payload;
		$this->addEncapsulatedToQueue($encapsulated, $immediate);
	}

	private function sendRawPacket(Packet $packet) : void
	{
		$this->sendRaw($packet);
	}

	private function sendRaw(Packet|string $packet) : void
	{
		if ($packet instanceof Packet) {
			$s = new PacketSerializer();
			$packet->encode($s);
			$buffer = $s->getBuffer();
		} else {
			$buffer = $packet;
		}
		$this->socket->writePacket($buffer);
	}
}
