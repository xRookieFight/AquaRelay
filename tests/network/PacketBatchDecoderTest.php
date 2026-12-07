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

use aquarelay\network\compression\ZlibCompressor;
use PHPUnit\Framework\TestCase;
use function iterator_to_array;
use function str_repeat;
use function zlib_encode;
use const ZLIB_ENCODING_RAW;

/**
 * @author xRookieFight
 * @since 1.0.2
 */
final class PacketBatchDecoderTest extends TestCase
{
	protected function setUp() : void
	{
		ZlibCompressor::reset();
	}

	public function testReadsCompressedAndPlainBatches() : void
	{
		$batch = "\x03abc\x01d";

		self::assertSame(['abc', 'd'], iterator_to_array(PacketBatchDecoder::decodeRaw("\x00" . zlib_encode($batch, ZLIB_ENCODING_RAW)), false));
		self::assertSame(['abc', 'd'], iterator_to_array(PacketBatchDecoder::decodeRaw("\xff" . $batch), false));
		self::assertSame(['abc', 'd'], iterator_to_array(PacketBatchDecoder::decodeRaw($batch, false), false));
	}

	public function testRejectsTruncatedBatch() : void
	{
		$this->expectException(PacketHandlingException::class);
		iterator_to_array(PacketBatchDecoder::decodeRaw("\xff\x05ab"), false);
	}

	public function testRejectsDecompressionBomb() : void
	{
		$bomb = zlib_encode(str_repeat("\x00", ZlibCompressor::DEFAULT_MAX_DECOMPRESSION_SIZE + 1), ZLIB_ENCODING_RAW, 9);

		$this->expectException(PacketHandlingException::class);
		iterator_to_array(PacketBatchDecoder::decodeRaw("\x00" . $bomb), false);
	}
}
