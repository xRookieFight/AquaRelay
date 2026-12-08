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

use aquarelay\network\compression\DecompressionException;
use aquarelay\network\compression\ZlibCompressor;
use aquarelay\network\protocol\EntityIdRewriter;
use aquarelay\network\protocol\RewriteData;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\DataDecodeException;
use pmmp\encoding\VarInt;
use pocketmine\network\mcpe\protocol\DataPacket;
use function strlen;
use function substr;

/**
 * Finds the batches PacketRelay would forward the way they came, so that the main thread doesn't have to look at them.
 * The main thread builds it and the network threads run it.
 */
final readonly class BatchFilter
{
	public const PASS = 0;
	/** The main thread has to see the packet. */
	public const STOP = 1;
	/** The packet starts with the runtime ID of an entity, it passes unless that is the player. */
	public const CHECK_RUNTIME_ID = 2;
	/** The packet passes if EntityIdRewriter::rewriteRaw() leaves it alone. */
	public const CHECK_RAW = 3;

	/** One player with a huge batch must not keep the others waiting, the main thread kicks them before it reads all of it. */
	private const MAX_PACKETS = 4096;
	private const BATCH_COMPRESSION_ZLIB = "\x00";
	private const BATCH_COMPRESSION_NONE = "\xff";

	/**
	 * @param array<int, int> $rules       by packet ID
	 * @param int             $defaultRule for packets that have no rule
	 */
	public function __construct(
		private array $rules,
		private int $defaultRule,
		private RewriteData $rewriteData
	) {}

	/**
	 * Expects a decrypted batch with its compression byte. Returns the number of packets in it, or null if the main
	 * thread has to handle it, which includes everything that is broken.
	 */
	public function countPassing(string $payload) : ?int
	{
		if ($payload === '') {
			return null;
		}

		try {
			$data = match ($payload[0]) {
				self::BATCH_COMPRESSION_ZLIB => ZlibCompressor::getInstance()->decompress(substr($payload, 1)),
				self::BATCH_COMPRESSION_NONE => substr($payload, 1),
				default => ''
			};

			return $data !== '' ? $this->scan($data) : null;
		} catch (DecompressionException | DataDecodeException) {
			return null;
		}
	}

	/**
	 * @throws DataDecodeException
	 */
	private function scan(string $data) : ?int
	{
		$in = new ByteBufferReader($data);
		$size = strlen($data);
		$rewriteData = $this->rewriteData;
		$count = 0;

		for ($offset = 0; $offset < $size; $offset = $end) {
			$length = VarInt::readUnsignedInt($in);
			$start = $in->getOffset();
			$end = $start + $length;
			if ($length === 0 || $end > $size) {
				return null;
			}

			$id = VarInt::readUnsignedInt($in) & DataPacket::PID_MASK;
			$rule = $this->rules[$id] ?? $this->defaultRule;
			if ($rule !== self::PASS) {
				if ($rule === self::STOP) {
					return null;
				}
				if ($rule === self::CHECK_RUNTIME_ID) {
					$runtimeId = VarInt::readUnsignedLong($in);
					if ($runtimeId === $rewriteData->entityId || $runtimeId === $rewriteData->originalEntityId) {
						return null;
					}
				} else {
					$packet = substr($data, $start, $length);
					if (EntityIdRewriter::rewriteRaw($packet, $id, $rewriteData) !== $packet) {
						return null;
					}
				}
			}
			if ($in->getOffset() > $end) {
				return null;
			}

			$in->setOffset($end);
			if (++$count > self::MAX_PACKETS) {
				return null;
			}
		}

		return $count;
	}
}
