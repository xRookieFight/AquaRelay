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

use aquarelay\network\handler\downstream\AbstractDownstreamPacketHandler;
use aquarelay\network\handler\upstream\AbstractUpstreamPacketHandler;
use PHPUnit\Framework\TestCase;
use pmmp\encoding\ByteBufferWriter;
use pmmp\encoding\VarInt;
use pocketmine\network\mcpe\protocol\ClientCacheStatusPacket;
use pocketmine\network\mcpe\protocol\PacketDecodeException;
use pocketmine\network\mcpe\protocol\PlayStatusPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\TransferPacket;

/**
 * Tests for PacketRelay raw passthrough, handler dispatch, and client packet filtering.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class PacketRelayTest extends TestCase
{
	public function testClientTransferPacketIsRejected() : void
	{
		$handler = $this->createUpstreamHandler(forwardUnhandled: true);
		$raw = PacketRelay::encode(TransferPacket::create('evil.example', 19132, false, null), ProtocolInfo::CURRENT_PROTOCOL);

		self::assertNull(PacketRelay::toBackend($raw, $handler, ProtocolInfo::CURRENT_PROTOCOL));
	}

	public function testUnhandledServerboundPacketPassesThroughWithoutDecoding() : void
	{
		$handler = $this->createUpstreamHandler(forwardUnhandled: true);
		// Valid serverbound packet ID (ClientCacheStatusPacket) followed by bogus trailing bytes.
		// If PacketRelay decoded it, decode would fail or alter it; raw passthrough leaves it untouched.
		$writer = new ByteBufferWriter();
		VarInt::writeUnsignedInt($writer, ClientCacheStatusPacket::NETWORK_ID);
		$raw = $writer->getData() . "\x01\xff\xfe";

		self::assertSame($raw, PacketRelay::toBackend($raw, $handler, ProtocolInfo::CURRENT_PROTOCOL));
	}

	public function testHandledUpstreamPacketConsumesOrForwards() : void
	{
		$seen = [];
		$handler = (new \ReflectionClass(new class($seen) extends AbstractUpstreamPacketHandler {
			/** @param list<bool> $seen */
			public function __construct(public array &$seen) {}

			public function shouldForwardUnhandled() : bool
			{
				return true;
			}

			public function handleClientCacheStatus(ClientCacheStatusPacket $packet) : bool
			{
				$this->seen[] = $packet->isEnabled();

				return $packet->isEnabled();
			}
		}));

		$instance = $handler->newInstanceWithoutConstructor();
		$instance->seen = &$seen;

		$consumedRaw = PacketRelay::encode(ClientCacheStatusPacket::create(true), ProtocolInfo::CURRENT_PROTOCOL);
		$forwardedRaw = PacketRelay::encode(ClientCacheStatusPacket::create(false), ProtocolInfo::CURRENT_PROTOCOL);

		self::assertNull(PacketRelay::toBackend($consumedRaw, $instance, ProtocolInfo::CURRENT_PROTOCOL));
		self::assertSame($forwardedRaw, PacketRelay::toBackend($forwardedRaw, $instance, ProtocolInfo::CURRENT_PROTOCOL));
		self::assertSame([true, false], $seen);
	}

	public function testDownstreamUnhandledPacketRespectsShouldForwardUnhandled() : void
	{
		$forwardingHandler = $this->createDownstreamHandler(forwardUnhandled: true);
		$blockingHandler = $this->createDownstreamHandler(forwardUnhandled: false);

		$raw = PacketRelay::encode(PlayStatusPacket::create(PlayStatusPacket::PLAYER_SPAWN), ProtocolInfo::CURRENT_PROTOCOL);

		self::assertSame($raw, PacketRelay::toClient($raw, $forwardingHandler, ProtocolInfo::CURRENT_PROTOCOL));
		self::assertNull(PacketRelay::toClient($raw, $blockingHandler, ProtocolInfo::CURRENT_PROTOCOL));
	}

	public function testMalformedHeaderThrowsPacketDecodeException() : void
	{
		$this->expectException(PacketDecodeException::class);
		PacketRelay::readId('');
	}

	private function createUpstreamHandler(bool $forwardUnhandled) : AbstractUpstreamPacketHandler
	{
		$class = new class extends AbstractUpstreamPacketHandler {
			public bool $forward = false;

			public function __construct() {}

			public function shouldForwardUnhandled() : bool
			{
				return $this->forward;
			}
		};
		$class->forward = $forwardUnhandled;

		return $class;
	}

	private function createDownstreamHandler(bool $forwardUnhandled) : AbstractDownstreamPacketHandler
	{
		$class = new class extends AbstractDownstreamPacketHandler {
			public bool $forward = false;

			public function __construct() {}

			public function shouldForwardUnhandled() : bool
			{
				return $this->forward;
			}
		};
		$class->forward = $forwardUnhandled;

		return $class;
	}
}
