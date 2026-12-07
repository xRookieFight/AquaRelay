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

use aquarelay\network\compression\DecompressionException;
use aquarelay\network\compression\ZlibCompressor;
use pmmp\encoding\ByteBufferReader;
use pocketmine\network\mcpe\protocol\PacketDecodeException;
use pocketmine\network\mcpe\protocol\serializer\PacketBatch;
use pocketmine\network\mcpe\protocol\types\CompressionAlgorithm;
use function ord;
use function substr;

final class PacketBatchDecoder
{
	/**
	 * Expects the batch without the RakNet game packet ID. A batch can start with 0xFE on its own, so that
	 * byte has to be stripped by the transport that added it.
	 *
	 * @return \Generator<int, string>
	 * @throws PacketHandlingException if the batch is corrupt
	 */
	public static function decodeRaw(string $payload, bool $expectCompressionByte = true) : \Generator
	{
		if ($payload === "") {
			return;
		}

		$data = $payload;
		if ($expectCompressionByte) {
			$compressionType = ord($payload[0]);

			if ($compressionType === CompressionAlgorithm::ZLIB->value) {
				try {
					$data = ZlibCompressor::getInstance()->decompress(substr($payload, 1));
				} catch (DecompressionException $e) {
					throw PacketHandlingException::wrap($e, "Decompressing error");
				}
			} elseif ($compressionType === CompressionAlgorithm::NONE->value || $compressionType >= 0x80) {
				$data = substr($payload, 1);
			}
		}

		if ($data === "") {
			return;
		}

		try {
			foreach (PacketBatch::decodeRaw(new ByteBufferReader($data)) as $buffer) {
				if ($buffer === "") {
					throw new PacketHandlingException("Empty packet in batch");
				}
				yield $buffer;
			}
		} catch (PacketDecodeException $e) {
			throw PacketHandlingException::wrap($e, "Batch decode error");
		}
	}
}
