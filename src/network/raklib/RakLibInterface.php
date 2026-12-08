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

use aquarelay\event\default\server\QueryRegenerateEvent;
use aquarelay\network\NetworkSession;
use aquarelay\network\raklib\ipc\PthreadsChannelReader;
use aquarelay\network\raklib\ipc\PthreadsChannelWriter;
use aquarelay\network\TransportType;
use aquarelay\ProxyServer;
use aquarelay\utils\MainLogger;
use aquarelay\utils\Utils;
use pmmp\thread\Thread as NativeThread;
use pocketmine\snooze\SleeperHandler;
use pocketmine\snooze\SleeperHandlerEntry;
use raklib\generic\DisconnectReason;
use raklib\protocol\EncapsulatedPacket;
use raklib\protocol\PacketReliability;
use raklib\server\ipc\RakLibToUserThreadMessageReceiver;
use raklib\server\ipc\UserToRakLibThreadMessageSender;
use raklib\server\ServerEventListener;
use function addcslashes;
use function implode;
use function random_int;
use function rtrim;
use function substr;

class RakLibInterface implements ServerEventListener
{
	public const MCPE_RAKNET_PACKET_ID = "\xfe";
	public const MCPE_RAKNET_PACKET_ID_BYTE = 0xfe;
	public const RAKNET_PROTOCOL_VERSION = 11;

	private const MAX_EVENTS_PER_RUN = 100;

	private int $tickCounter = 0;

	private readonly SleeperHandlerEntry $sleeperEntry;
	private RakLibServerThread $thread;
	private RakLibToUserThreadMessageReceiver $eventReceiver;
	private UserToRakLibThreadMessageSender $interface;

	/** @var NetworkSession[] */
	private array $sessions = [];

	/** @var callable(int, string, int): ?NetworkSession null if the client has to go */
	private $onConnect;

	/** @var callable(NetworkSession, string): void */
	private $onPacket;

	/** @var callable(NetworkSession, string): void */
	private $onDisconnect;

	/** @var callable(NetworkSession, int): void */
	private $onPing;
	private int $rakServerId;

	public function __construct(string $mainPath, MainLogger $logger, string $address, int $port, int $maxMtu, SleeperHandler $sleeper)
	{
		$this->rakServerId = random_int(0, 1000000);
		$this->sleeperEntry = $sleeper->addNotifier($this->processEvents(...));
		$this->thread = new RakLibServerThread($mainPath, $logger, $address, $port, $maxMtu, self::RAKNET_PROTOCOL_VERSION, $this->rakServerId, $this->sleeperEntry);

		$this->eventReceiver = new RakLibToUserThreadMessageReceiver(
			new PthreadsChannelReader($this->thread->getReadBuffer())
		);
		$this->interface = new UserToRakLibThreadMessageSender(
			new PthreadsChannelWriter($this->thread->getWriteBuffer())
		);
	}

	public function getInterface() : UserToRakLibThreadMessageSender
	{
		return $this->interface;
	}

	public function setHandlers(callable $onConnect, callable $onPacket, callable $onDisconnect, callable $onPing) : void
	{
		$this->onConnect = $onConnect;
		$this->onPacket = $onPacket;
		$this->onDisconnect = $onDisconnect;
		$this->onPing = $onPing;
	}

	public function start() : void
	{
		$this->thread->start(NativeThread::INHERIT_NONE);
	}

	private function processEvents() : void
	{
		for ($i = 0; $this->eventReceiver->handle($this); ++$i) {
			// busy players must not keep us from reading what the backends send
			if ($i >= self::MAX_EVENTS_PER_RUN) {
				$this->sleeperEntry->createNotifier()->wakeupSleeper();

				return;
			}
		}
	}

	public function tick() : void
	{
		if (++$this->tickCounter >= 20) {
			$this->tickCounter = 0;
			$server = ProxyServer::getInstance();
			$this->setName($server);
		}
	}

	public function sendPacket(int $sessionId, string $payload, bool $immediate = true, ?int $receiptId = null) : void
	{
		$pk = new EncapsulatedPacket();
		$pk->buffer = self::MCPE_RAKNET_PACKET_ID . $payload;
		$pk->reliability = PacketReliability::RELIABLE_ORDERED;
		$pk->orderChannel = 0;
		$pk->identifierACK = $receiptId;

		$this->interface->sendEncapsulated($sessionId, $pk, $immediate);
	}

	public function closeSession(int $sessionId) : void
	{
		$this->interface->closeSession($sessionId);
	}

	public function shutdown() : void
	{
		$this->thread->stop();
		$this->thread->join();
	}

	public function onClientConnect(int $sessionId, string $address, int $port, int $clientID) : void
	{
		$session = ($this->onConnect)($sessionId, $address, $port);
		if ($session === null) {
			$this->interface->closeSession($sessionId);
			return;
		}
		$this->sessions[$sessionId] = $session;
	}

	public function onPacketReceive(int $sessionId, string $packet) : void
	{
		$session = $this->sessions[$sessionId] ?? null;
		if ($session !== null && $packet !== '' && $packet[0] === self::MCPE_RAKNET_PACKET_ID) {
			($this->onPacket)($session, substr($packet, 1));
		}
	}

	public function onClientDisconnect(int $sessionId, int $reason) : void
	{
		$session = $this->sessions[$sessionId] ?? null;
		if ($session !== null) {
			unset($this->sessions[$sessionId]);
			($this->onDisconnect)($session, match ($reason) {
				DisconnectReason::CLIENT_DISCONNECT => 'Client disconnected',
				DisconnectReason::PEER_TIMEOUT => 'Session timed out',
				DisconnectReason::CLIENT_RECONNECT => 'New session established on same IP and port',
				default => DisconnectReason::toString($reason)
			});
		}
	}

	public function close(int $sessionId) : void
	{
		if (isset($this->sessions[$sessionId])) {
			unset($this->sessions[$sessionId]);
			$this->interface->closeSession($sessionId);
		}
	}

	public function setPacketLimit(int $limit) : void
	{
		$this->interface->setPacketsPerTickLimit($limit);
	}

	public function setPortCheck(bool $check) : void
	{
		$this->interface->setPortCheck($check);
	}

	public function setName(ProxyServer $server) : void
	{
		$ev = new QueryRegenerateEvent($server->getMotd(),$server->getSubMotd(), $server->getMaxPlayers(), $server->getOnlinePlayerCount());
		$ev->call();
		$protocol = TransportType::RAKNET->getLatestProtocol();
		$this->interface->setName(
			implode(
				';',
				[
					'MCPE',
					rtrim(addcslashes($ev->getName(), ';'), '\\'),
					$protocol,
					Utils::protocolIdToVersion($protocol),
					$ev->getCurrentPlayers(),
					$ev->getMaxPlayers(),
					$this->rakServerId,
					rtrim(addcslashes($ev->getSubMotd(), ';'), '\\'),
					'Survival', // This shouldn't matter since we're a proxy
				]
			) . ';'
		);
	}

	public function onPingMeasure(int $sessionId, int $pingMS) : void
	{
		$session = $this->sessions[$sessionId] ?? null;
		if ($session !== null) {
			($this->onPing)($session, $pingMS);
		}
	}

	public function onPacketAck(int $sessionId, int $identifierACK) : void {}

	public function onBandwidthStatsUpdate(int $bytesSentDiff, int $bytesReceivedDiff) : void {}

	public function onRawPacketReceive(string $address, int $port, string $payload) : void {}
}
