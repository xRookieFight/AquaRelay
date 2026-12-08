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

namespace aquarelay\network\handler\downstream;

use aquarelay\network\backend\BackendConnection;
use aquarelay\player\Player;
use aquarelay\utils\MainLogger;
use pocketmine\network\mcpe\protocol\PacketHandlerDefaultImplTrait;
use pocketmine\network\mcpe\protocol\PacketHandlerInterface;

abstract class AbstractDownstreamPacketHandler implements PacketHandlerInterface
{
	use PacketHandlerDefaultImplTrait;

	public function __construct(
		protected Player $player,
		protected MainLogger $logger,
		protected ?BackendConnection $connection = null
	) {
		// NOOP
	}

	public function getPlayer() : Player
	{
		return $this->player;
	}

	public function getConnection() : ?BackendConnection
	{
		return $this->connection;
	}

	public function shouldForwardUnhandled() : bool
	{
		return true;
	}

	/**
	 * Called before decoding a backend packet. Return true to consume the raw buffer without decoding or forwarding it.
	 */
	public function interceptRaw(string $buffer, int $packetId) : bool
	{
		return false;
	}

	public function setUp() : void {}
}
