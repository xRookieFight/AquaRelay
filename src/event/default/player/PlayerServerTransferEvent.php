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

use aquarelay\event\Cancellable;
use aquarelay\event\CancellableTrait;
use aquarelay\player\Player;
use aquarelay\server\BackendServer;

/**
 * Called before a player begins connecting to a backend server, allowing plugins to cancel or redirect the target.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
class PlayerServerTransferEvent extends PlayerEvent implements Cancellable
{
	use CancellableTrait;

	public function __construct(
		Player $player,
		private readonly ?BackendServer $fromServer,
		private BackendServer $targetServer,
		private string $cancelReason = 'Disconnected from proxy'
	) {
		$this->player = $player;
	}

	public function getFromServer() : ?BackendServer
	{
		return $this->fromServer;
	}

	public function getTargetServer() : BackendServer
	{
		return $this->targetServer;
	}

	public function setTargetServer(BackendServer $targetServer) : void
	{
		$this->targetServer = $targetServer;
	}

	public function getCancelReason() : string
	{
		return $this->cancelReason;
	}

	public function setCancelReason(string $cancelReason) : void
	{
		$this->cancelReason = $cancelReason;
	}
}
