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

namespace aquarelay\event;

use aquarelay\event\default\network\BackendPacketEvent;
use aquarelay\event\default\network\ClientPacketEvent;
use aquarelay\event\default\player\PlayerBackendDisconnectEvent;
use aquarelay\event\default\player\PlayerLoginEvent;
use aquarelay\event\default\player\PlayerPreLoginEvent;
use aquarelay\event\default\player\PlayerServerTransferEvent;
use aquarelay\event\default\player\PlayerTransferredEvent;
use aquarelay\network\handler\downstream\AbstractDownstreamPacketHandler;
use aquarelay\network\handler\upstream\AbstractUpstreamPacketHandler;
use aquarelay\network\NetworkSession;
use aquarelay\network\PacketRelay;
use aquarelay\player\Player;
use aquarelay\server\BackendServer;
use aquarelay\utils\LoginData;
use PHPUnit\Framework\TestCase;
use pmmp\encoding\ByteBufferWriter;
use pmmp\encoding\VarInt;
use pocketmine\network\mcpe\protocol\ClientCacheStatusPacket;
use pocketmine\network\mcpe\protocol\PlayStatusPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\TransferPacket;
use Ramsey\Uuid\Uuid;

/**
 * Tests for lifecycle events and lazy-decoded cancellable packet events.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class NetworkAndPlayerEventsTest extends TestCase
{
	protected function setUp() : void
	{
		HandlerList::unregisterAll();
	}

	protected function tearDown() : void
	{
		HandlerList::unregisterAll();
	}

	public function testLifecycleEventGettersAndMutators() : void
	{
		$session = (new \ReflectionClass(NetworkSession::class))->newInstanceWithoutConstructor();
		$player = (new \ReflectionClass(Player::class))->newInstanceWithoutConstructor();
		$loginData = new LoginData('Steve', Uuid::uuid4(), '12345', [], '', ProtocolInfo::CURRENT_PROTOCOL);
		$serverA = BackendServer::create('lobby-1', '127.0.0.1', 19133, 1);
		$serverB = BackendServer::create('lobby-2', '127.0.0.1', 19134, 2);

		$preLogin = new PlayerPreLoginEvent($session, $loginData, 'Default');
		self::assertSame('Steve', $preLogin->getUsername());
		self::assertSame('12345', $preLogin->getXuid());
		$preLogin->setKickReason('Maintenance');
		$preLogin->setCancelled(true);
		self::assertTrue($preLogin->isCancelled());
		self::assertSame('Maintenance', $preLogin->getKickReason());

		$login = new PlayerLoginEvent($player);
		$login->setKickReason('Full');
		$login->setCancelled(true);
		self::assertSame($player, $login->getPlayer());
		self::assertTrue($login->isCancelled());
		self::assertSame('Full', $login->getKickReason());

		$transfer = new PlayerServerTransferEvent($player, $serverA, $serverB);
		self::assertSame($serverA, $transfer->getFromServer());
		self::assertSame($serverB, $transfer->getTargetServer());
		$transfer->setTargetServer($serverA);
		self::assertSame($serverA, $transfer->getTargetServer());
		$transfer->setCancelled(true);
		self::assertTrue($transfer->isCancelled());

		$transferred = new PlayerTransferredEvent($player, $serverA, $serverB);
		self::assertSame($serverA, $transferred->getFromServer());
		self::assertSame($serverB, $transferred->getToServer());

		$disconnect = new PlayerBackendDisconnectEvent($player, $serverA, 'Server closed', false, $serverB, 'Lost');
		self::assertSame($serverA, $disconnect->getServer());
		self::assertFalse($disconnect->isKicked());
		self::assertSame($serverB, $disconnect->getFallbackServer());
		$disconnect->setFallbackServer(null);
		$disconnect->setDisconnectMessage('Custom message');
		self::assertNull($disconnect->getFallbackServer());
		self::assertSame('Custom message', $disconnect->getDisconnectMessage());
	}

	public function testClientPacketEventLazyDecodeCancelAndModify() : void
	{
		$session = (new \ReflectionClass(NetworkSession::class))->newInstanceWithoutConstructor();
		$handler = new class extends AbstractUpstreamPacketHandler {
			public function __construct() {}

			public function shouldForwardUnhandled() : bool
			{
				return true;
			}
		};

		// Without handlers registered, PacketRelay skips event creation completely.
		self::assertFalse(HandlerList::hasHandlers(ClientPacketEvent::class));

		$decodedFlags = [];
		$listener = new class($decodedFlags) implements Listener {
			/** @param list<bool> $decodedFlags */
			public function __construct(public array &$decodedFlags) {}

			public function onClientPacket(ClientPacketEvent $event) : void
			{
				// Never calls getPacket() -> packet stays undecoded.
				$this->decodedFlags[] = $event->isDecoded();
			}
		};
		HandlerList::register($listener);
		self::assertTrue(HandlerList::hasHandlers(ClientPacketEvent::class));

		$writer = new ByteBufferWriter();
		VarInt::writeUnsignedInt($writer, ClientCacheStatusPacket::NETWORK_ID);
		$raw = $writer->getData() . "\x01";

		$result = PacketRelay::toBackend($raw, $handler, ProtocolInfo::CURRENT_PROTOCOL, null, $session);
		self::assertSame($raw, $result);
		self::assertSame([false], $decodedFlags);

		// Cancel listener drops the packet.
		HandlerList::unregisterAll();
		HandlerList::register(new class implements Listener {
			public function onClientPacket(ClientPacketEvent $event) : void
			{
				$pk = $event->getPacket();
				if ($pk instanceof ClientCacheStatusPacket && $pk->isEnabled()) {
					$event->setCancelled(true);
				}
			}
		});
		$enabledRaw = PacketRelay::encode(ClientCacheStatusPacket::create(true), ProtocolInfo::CURRENT_PROTOCOL);
		$disabledRaw = PacketRelay::encode(ClientCacheStatusPacket::create(false), ProtocolInfo::CURRENT_PROTOCOL);
		self::assertNull(PacketRelay::toBackend($enabledRaw, $handler, ProtocolInfo::CURRENT_PROTOCOL, null, $session));
		self::assertSame($disabledRaw, PacketRelay::toBackend($disabledRaw, $handler, ProtocolInfo::CURRENT_PROTOCOL, null, $session));

		// Client TransferPacket is rejected even if a listener tries to allow or inject it.
		$transferRaw = PacketRelay::encode(TransferPacket::create('evil', 19132, false, null), ProtocolInfo::CURRENT_PROTOCOL);
		self::assertNull(PacketRelay::toBackend($transferRaw, $handler, ProtocolInfo::CURRENT_PROTOCOL, null, $session));
	}

	public function testBackendPacketEventLazyDecodeCancelAndModify() : void
	{
		$session = (new \ReflectionClass(NetworkSession::class))->newInstanceWithoutConstructor();
		$player = (new \ReflectionClass(Player::class))->newInstanceWithoutConstructor();
		$sessionProp = (new \ReflectionClass(Player::class))->getProperty('upstreamSession');
		$sessionProp->setValue($player, $session);

		$server = BackendServer::create('lobby-1', '127.0.0.1', 19133, 1);
		$handler = new class($player) extends AbstractDownstreamPacketHandler {
			public function __construct(Player $player)
			{
				$this->player = $player;
			}
		};

		HandlerList::register(new class implements Listener {
			public function onBackendPacket(BackendPacketEvent $event) : void
			{
				if ($event->getPacketId() === PlayStatusPacket::NETWORK_ID) {
					$pk = $event->getPacket();
					if ($pk instanceof PlayStatusPacket && $pk->status === PlayStatusPacket::LOGIN_SUCCESS) {
						$event->setPacket(PlayStatusPacket::create(PlayStatusPacket::PLAYER_SPAWN));
					}
				}
			}
		});

		$inRaw = PacketRelay::encode(PlayStatusPacket::create(PlayStatusPacket::LOGIN_SUCCESS), ProtocolInfo::CURRENT_PROTOCOL);
		$outRaw = PacketRelay::toClient($inRaw, $handler, ProtocolInfo::CURRENT_PROTOCOL, null, $server);
		self::assertNotNull($outRaw);
		self::assertNotSame($inRaw, $outRaw);

		$decoded = PacketRelay::decode($outRaw, ProtocolInfo::CURRENT_PROTOCOL);
		self::assertInstanceOf(PlayStatusPacket::class, $decoded);
		self::assertSame(PlayStatusPacket::PLAYER_SPAWN, $decoded->status);
	}
}
