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

namespace aquarelay\event\default\network;

use aquarelay\player\Player;
use aquarelay\server\BackendServer;

/**
 * Called when a packet arrives from a backend server. Only dispatched when listeners are registered.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
class BackendPacketEvent extends PacketEvent
{
	public function __construct(
		private readonly Player $player,
		private readonly BackendServer $server,
		int $packetId,
		string $rawBuffer,
		int $protocolId
	) {
		parent::__construct($player->getNetworkSession(), $packetId, $rawBuffer, $protocolId);
	}

	public function getPlayer() : Player
	{
		return $this->player;
	}

	public function getServer() : BackendServer
	{
		return $this->server;
	}
}
