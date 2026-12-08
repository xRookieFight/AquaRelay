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

namespace aquarelay\event\default\player;

use aquarelay\player\Player;
use aquarelay\server\BackendServer;

/**
 * Called when a player's backend connection ends and the proxy decides whether to fall back or disconnect.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
class PlayerBackendDisconnectEvent extends PlayerEvent
{
	public function __construct(
		Player $player,
		private readonly BackendServer $server,
		private readonly string $reason,
		private readonly bool $kicked,
		private ?BackendServer $fallbackServer,
		private string $disconnectMessage
	) {
		$this->player = $player;
	}

	public function getServer() : BackendServer
	{
		return $this->server;
	}

	public function getReason() : string
	{
		return $this->reason;
	}

	public function isKicked() : bool
	{
		return $this->kicked;
	}

	public function getFallbackServer() : ?BackendServer
	{
		return $this->fallbackServer;
	}

	public function setFallbackServer(?BackendServer $fallbackServer) : void
	{
		$this->fallbackServer = $fallbackServer;
	}

	public function getDisconnectMessage() : string
	{
		return $this->disconnectMessage;
	}

	public function setDisconnectMessage(string $disconnectMessage) : void
	{
		$this->disconnectMessage = $disconnectMessage;
	}
}
