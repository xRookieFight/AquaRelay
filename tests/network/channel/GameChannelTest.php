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

namespace aquarelay\network\channel;

use aquarelay\network\compression\ZlibCompressor;
use aquarelay\network\encryption\EncryptionContext;
use aquarelay\network\encryption\EncryptionException;
use aquarelay\network\handler\downstream\AbstractDownstreamPacketHandler;
use aquarelay\network\handler\downstream\DownstreamInGameHandler;
use aquarelay\network\handler\upstream\AbstractUpstreamPacketHandler;
use aquarelay\network\handler\upstream\UpstreamInGameHandler;
use aquarelay\network\PacketRelay;
use aquarelay\network\protocol\RewriteData;
use PHPUnit\Framework\TestCase;
use pmmp\encoding\ByteBufferWriter;
use pmmp\encoding\VarInt;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\DataPacket;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\RemoveActorPacket;
use pocketmine\network\mcpe\protocol\serializer\PacketBatch;
use pocketmine\network\mcpe\protocol\SetActorMotionPacket;
use pocketmine\network\mcpe\protocol\SetTimePacket;
use pocketmine\network\mcpe\protocol\TakeItemActorPacket;
use pocketmine\network\mcpe\protocol\TextPacket;
use pocketmine\network\mcpe\protocol\TransferPacket;
use function array_fill;
use function random_bytes;
use function str_repeat;

/**
 * Tests for the encryption and the filter network threads apply to batches.
 */
final class GameChannelTest extends TestCase
{
	public function testBatchOfUnhandledPacketsPasses() : void
	{
		$batch = [$this->encode(SetTimePacket::create(5)), $this->encode($this->motion(77))];
		$filter = $this->toClient();

		self::assertSame(2, $filter->countPassing($this->zlib($batch)));
		self::assertSame(2, $filter->countPassing("\xff" . $this->batch($batch)));
	}

	public function testOneHandledPacketStopsTheBatch() : void
	{
		$batch = [$this->encode(SetTimePacket::create(5)), $this->encode(TransferPacket::create('a', 1, false, null, null))];

		self::assertNull($this->toClient()->countPassing($this->zlib($batch)));
	}

	public function testClientsCanOnlySendServerboundPackets() : void
	{
		$filter = PacketRelay::createFilter($this->handler(UpstreamInGameHandler::class), new RewriteData());
		$input = VarInt::packUnsignedInt(PlayerAuthInputPacket::NETWORK_ID) . 'x';

		self::assertSame(1, $filter->countPassing($this->zlib([$input])));
		self::assertNull($filter->countPassing($this->zlib([$this->encode(SetTimePacket::create(5))])));
		self::assertNull($filter->countPassing($this->zlib([$this->encode(TextPacket::raw('hi'))])));
		self::assertNull($filter->countPassing($this->zlib([VarInt::packUnsignedInt(DataPacket::PID_MASK)])));
	}

	public function testPacketsWithTheIdsOfThePlayerAreStopped() : void
	{
		$rewriteData = $this->rewriteData();
		$filter = $this->toClient($rewriteData);

		self::assertSame(1, $filter->countPassing($this->zlib([$this->encode($this->motion(77))])));
		self::assertNull($filter->countPassing($this->zlib([$this->encode($this->motion(1))])));
		self::assertNull($filter->countPassing($this->zlib([$this->encode($this->motion(300000))])));
		// has IDs the filter can't check
		self::assertNull($filter->countPassing($this->zlib([$this->encode(TakeItemActorPacket::create(77, 78))])));
		self::assertNull($filter->countPassing($this->zlib([$this->encode(RemoveActorPacket::create(77))])));

		$toBackend = PacketRelay::createFilter($this->handler(UpstreamInGameHandler::class), $rewriteData);
		$input = VarInt::packUnsignedInt(PlayerAuthInputPacket::NETWORK_ID) . str_repeat("\x7f", 20);
		self::assertSame(1, $toBackend->countPassing($this->zlib([$input])));
		self::assertNull($toBackend->countPassing($this->zlib([$input . VarInt::packSignedLong(300000)])));
	}

	public function testBrokenBatchesAreStopped() : void
	{
		$filter = $this->toClient();
		$packet = $this->encode(SetTimePacket::create(5));

		self::assertNull($filter->countPassing(''));
		self::assertNull($filter->countPassing("\x00garbage"));
		self::assertNull($filter->countPassing("\x01" . $this->batch([$packet])));
		self::assertNull($filter->countPassing($this->zlib([''])));
		self::assertNull($filter->countPassing("\xff" . $this->batch([$packet]) . "\x05a"));
		// the header is longer than the packet
		self::assertNull($filter->countPassing("\xff\x01\xff\x01"));
		self::assertNull($filter->countPassing($this->zlib(array_fill(0, 5000, $packet))));
	}

	public function testFilterSurvivesTheWayToTheThread() : void
	{
		$payload = $this->zlib([$this->encode(SetTimePacket::create(5))]);
		$channel = new GameChannel();
		self::assertNull($channel->encodePassing($payload));

		$channel->setFilter(GameChannel::encodeFilter(7, $this->toClient($this->rewriteData())));
		$passed = $channel->encodePassing($payload);
		self::assertNotNull($passed);
		self::assertSame([7, 1, $payload], GameChannel::decodePassing($passed));

		$channel->setFilter(GameChannel::encodeFilter(8, null));
		self::assertNull($channel->encodePassing($payload));
	}

	public function testOutdatedFiltersAreNotCurrent() : void
	{
		$sent = 0;
		$sync = new FilterSync(function (string $filter) use (&$sent) : void {
			++$sent;
		});
		$handler = $this->handler(DownstreamInGameHandler::class);
		$rewriteData = new RewriteData();

		$sync->update($handler, $rewriteData);
		$sync->update($handler, $rewriteData);
		self::assertSame(1, $sent);
		self::assertTrue($sync->isCurrent(1, $handler, $rewriteData));
		self::assertFalse($sync->isCurrent(1, null, $rewriteData));
		self::assertFalse($sync->isCurrent(1, $handler, $this->rewriteData()));

		$sync->update($handler, $this->rewriteData());
		self::assertSame(2, $sent);
		self::assertFalse($sync->isCurrent(1, $handler, $this->rewriteData()));
		self::assertTrue($sync->isCurrent(2, $handler, $this->rewriteData()));
	}

	public function testHandshakeIsTheLastBatchWithoutEncryption() : void
	{
		$key = random_bytes(32);
		$channel = new GameChannel();
		$client = EncryptionContext::fakeGCM($key);

		self::assertSame('before', $channel->encrypt('before'));
		$channel->enableEncryptionAfterNextBatch($key);
		self::assertSame('handshake', $channel->encrypt('handshake'));
		self::assertSame('answer', $channel->decrypt($client->encrypt('answer')));
		self::assertSame('after', $client->decrypt($channel->encrypt('after')));

		$this->expectException(EncryptionException::class);
		$channel->decrypt('this is not encrypted');
	}

	private function toClient(?RewriteData $rewriteData = null) : BatchFilter
	{
		return PacketRelay::createFilter($this->handler(DownstreamInGameHandler::class), $rewriteData ?? new RewriteData());
	}

	private function rewriteData() : RewriteData
	{
		$rewriteData = new RewriteData();
		$rewriteData->entityId = 1;
		$rewriteData->originalEntityId = 300000;
		$rewriteData->uniqueEntityId = 1;
		$rewriteData->originalUniqueEntityId = 300000;

		return $rewriteData;
	}

	/**
	 * @template T of AbstractDownstreamPacketHandler|AbstractUpstreamPacketHandler
	 * @param class-string<T> $class
	 * @return T
	 */
	private function handler(string $class) : AbstractDownstreamPacketHandler|AbstractUpstreamPacketHandler
	{
		return (new \ReflectionClass($class))->newInstanceWithoutConstructor();
	}

	private function motion(int $id) : SetActorMotionPacket
	{
		return SetActorMotionPacket::create($id, new Vector3(1, 2, 3), 5);
	}

	private function encode(DataPacket $packet) : string
	{
		return PacketRelay::encode($packet, ProtocolInfo::CURRENT_PROTOCOL);
	}

	/**
	 * @param list<string> $packets
	 */
	private function batch(array $packets) : string
	{
		$writer = new ByteBufferWriter();
		PacketBatch::encodeRaw($writer, $packets);

		return $writer->getData();
	}

	/**
	 * @param list<string> $packets
	 */
	private function zlib(array $packets) : string
	{
		return "\x00" . ZlibCompressor::getInstance()->compress($this->batch($packets));
	}
}
