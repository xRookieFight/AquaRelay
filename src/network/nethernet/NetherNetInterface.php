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

namespace aquarelay\network\nethernet;

use altay\netherlib\ipc\NetherLibToUserThreadMessageReceiver;
use altay\netherlib\ipc\UserToNetherLibThreadMessageSender;
use altay\netherlib\ServerListener;
use aquarelay\event\default\server\QueryRegenerateEvent;
use aquarelay\network\nethernet\ipc\PthreadsChannelReader;
use aquarelay\network\nethernet\ipc\PthreadsChannelWriter;
use aquarelay\network\NetworkSession;
use aquarelay\ProxyServer;
use aquarelay\utils\MainLogger;
use pmmp\thread\Thread as NativeThread;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\snooze\SleeperHandler;
use pocketmine\snooze\SleeperHandlerEntry;
use function implode;
use function str_replace;

/**
 * Accepts players over NetherNet. Payloads are bare batches here, the 0xFE game packet ID only exists on RakNet.
 */
class NetherNetInterface implements ServerListener
{
	private const MAX_EVENTS_PER_RUN = 100;

	private int $tickCounter = 0;

	private readonly SleeperHandlerEntry $sleeperEntry;
	private NetherNetServerThread $thread;
	private NetherLibToUserThreadMessageReceiver $eventReceiver;
	private UserToNetherLibThreadMessageSender $interface;

	/** @var NetworkSession[] */
	private array $sessions = [];
	private bool $running = false;

	/** @var \Closure(int, string, int, ?string) : ?NetworkSession null if the client has to go */
	private \Closure $onConnect;

	/** @var \Closure(NetworkSession, string) : void */
	private \Closure $onPacket;

	/** @var \Closure(NetworkSession, string) : void */
	private \Closure $onDisconnect;

	/** @var \Closure(NetworkSession, int) : void */
	private \Closure $onPing;

	public function __construct(
		private MainLogger $logger,
		NetherNetServerFactory $factory,
		private int $networkId,
		SleeperHandler $sleeper
	) {
		$this->sleeperEntry = $sleeper->addNotifier($this->processEvents(...));
		$this->thread = new NetherNetServerThread($logger, $factory, $this->sleeperEntry);

		$this->eventReceiver = new NetherLibToUserThreadMessageReceiver(
			new PthreadsChannelReader($this->thread->getReadBuffer())
		);
		$this->interface = new UserToNetherLibThreadMessageSender(
			new PthreadsChannelWriter($this->thread->getWriteBuffer())
		);
	}

	public function getInterface() : UserToNetherLibThreadMessageSender
	{
		return $this->interface;
	}

	public function setHandlers(\Closure $onConnect, \Closure $onPacket, \Closure $onDisconnect, \Closure $onPing) : void
	{
		$this->onConnect = $onConnect;
		$this->onPacket = $onPacket;
		$this->onDisconnect = $onDisconnect;
		$this->onPing = $onPing;
	}

	public function start() : void
	{
		$this->running = true;
		$this->thread->start(NativeThread::INHERIT_NONE);
	}

	public function isRunning() : bool
	{
		return $this->running;
	}

	private function processEvents() : void
	{
		for ($i = 0; $this->running && $this->eventReceiver->handle($this); ++$i) {
			// busy players must not keep us from reading what the backends send
			if ($i >= self::MAX_EVENTS_PER_RUN) {
				$this->sleeperEntry->createNotifier()->wakeupSleeper();

				return;
			}
		}
	}

	public function tick() : void
	{
		if (!$this->running) {
			return;
		}

		if ($this->thread->isFinished()) {
			$this->running = false;
			$this->logger->error('NetherNet is not running, players on 1.26.50 and newer cannot join');
			foreach ($this->sessions as $sessionId => $session) {
				unset($this->sessions[$sessionId]);
				($this->onDisconnect)($session, 'NetherNet stopped');
			}

			return;
		}

		if (++$this->tickCounter >= 20) {
			$this->tickCounter = 0;
			$this->setName(ProxyServer::getInstance());
		}
	}

	public function sendPacket(int $sessionId, string $payload, bool $immediate = true, ?int $receiptId = null) : void
	{
		$this->interface->sendPacket($sessionId, $payload, $immediate, $receiptId);
	}

	public function close(int $sessionId) : void
	{
		if (isset($this->sessions[$sessionId])) {
			unset($this->sessions[$sessionId]);
			$this->interface->closeSession($sessionId);
		}
	}

	public function shutdown() : void
	{
		if ($this->thread->isStarted()) {
			$this->running = false;
			$this->interface->shutdown();
			$this->thread->join();
		}
	}

	public function setName(ProxyServer $server) : void
	{
		$ev = new QueryRegenerateEvent($server->getMotd(),$server->getSubMotd(), $server->getMaxPlayers(), $server->getOnlinePlayerCount());
		$ev->call();
		$this->interface->setName(
			implode(
				';',
				[
					'MCPE',
					str_replace(';', '', $ev->getName()), // NetherLib splits on every semicolon, escaped or not
					ProtocolInfo::CURRENT_PROTOCOL,
					ProtocolInfo::MINECRAFT_VERSION_NETWORK,
					$ev->getCurrentPlayers(),
					$ev->getMaxPlayers(),
					$this->networkId,
					str_replace(';', '', $ev->getSubMotd()),
					'Survival', // This shouldn't matter since we're a proxy
				]
			) . ';'
		);
	}

	public function onSessionOpen(int $sessionId, string $address, int $port, ?string $authenticatedPublicKey) : void
	{
		$session = ($this->onConnect)($sessionId, $address, $port, $authenticatedPublicKey);
		if ($session === null) {
			$this->interface->closeSession($sessionId);
			return;
		}
		$this->sessions[$sessionId] = $session;
	}

	public function onSessionClose(int $sessionId, string $reason) : void
	{
		$session = $this->sessions[$sessionId] ?? null;
		if ($session !== null) {
			unset($this->sessions[$sessionId]);
			($this->onDisconnect)($session, $reason);
		}
	}

	public function onPacketReceive(int $sessionId, string $payload) : void
	{
		$session = $this->sessions[$sessionId] ?? null;
		if ($session !== null) {
			($this->onPacket)($session, $payload);
		}
	}

	public function onPingUpdate(int $sessionId, int $pingMS) : void
	{
		$session = $this->sessions[$sessionId] ?? null;
		if ($session !== null) {
			($this->onPing)($session, $pingMS);
		}
	}

	public function onPacketAck(int $sessionId, int $receiptId) : void {}

	public function onBandwidthUpdate(int $bytesSentDiff, int $bytesReceivedDiff) : void {}
}
