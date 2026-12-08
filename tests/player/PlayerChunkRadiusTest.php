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

namespace aquarelay\player;

use PHPUnit\Framework\TestCase;

/**
 * Tests for Player requested chunk radius preservation.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class PlayerChunkRadiusTest extends TestCase
{
	public function testRequestedChunkRadiusDefaultsAndUpdates() : void
	{
		$player = (new \ReflectionClass(Player::class))->newInstanceWithoutConstructor();

		self::assertSame(8, $player->getRequestedChunkRadius());
		self::assertSame(8, $player->getRequestedMaxChunkRadius());

		$player->setRequestedChunkRadius(12, 16);
		self::assertSame(12, $player->getRequestedChunkRadius());
		self::assertSame(16, $player->getRequestedMaxChunkRadius());

		$packet = $player->createChunkRadiusPacket();
		self::assertSame(12, $packet->radius);
		self::assertSame(16, $packet->maxRadius);

		// Non-positive radius is ignored, maxRadius falls back to radius when unset.
		$player->setRequestedChunkRadius(0, 0);
		self::assertSame(12, $player->getRequestedChunkRadius());

		$player->setRequestedChunkRadius(5, 0);
		self::assertSame(5, $player->getRequestedChunkRadius());
		self::assertSame(5, $player->getRequestedMaxChunkRadius());
	}
}
