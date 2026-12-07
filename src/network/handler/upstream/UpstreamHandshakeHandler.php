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

namespace aquarelay\network\handler\upstream;

use pocketmine\network\mcpe\protocol\ClientToServerHandshakePacket;

/**
 * Waits for the first encrypted packet, which proves that the client owns the key of its login.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
class UpstreamHandshakeHandler extends AbstractUpstreamPacketHandler
{
	public function handleClientToServerHandshake(ClientToServerHandshakePacket $packet) : bool
	{
		$this->session->onClientLoginSuccess();

		return true;
	}
}
