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

use pocketmine\network\mcpe\protocol\DataPacket;

/**
 * The connection between the proxy and the backend server a player is on.
 */
interface BackendClient
{
	public function connect() : void;

	/**
	 * Returns whether the login on the backend is done. Packets sent before that are queued.
	 */
	public function isConnected() : bool;

	public function sendGamePacket(DataPacket $packet) : void;

	public function tick() : void;

	/**
	 * Drops the connection without telling the player about it.
	 */
	public function close() : void;

	public function disconnect() : void;
}
