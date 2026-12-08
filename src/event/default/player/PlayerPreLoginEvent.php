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
use aquarelay\event\Event;
use aquarelay\network\NetworkSession;
use aquarelay\utils\LoginData;
use Ramsey\Uuid\UuidInterface;

/**
 * Called after a client's login identity is verified and before the Player instance is created.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
class PlayerPreLoginEvent extends Event implements Cancellable
{
	use CancellableTrait;

	public function __construct(
		private readonly NetworkSession $session,
		private readonly LoginData $loginData,
		private string $kickReason = 'Disconnected from proxy'
	) {}

	public function getSession() : NetworkSession
	{
		return $this->session;
	}

	public function getLoginData() : LoginData
	{
		return $this->loginData;
	}

	public function getUsername() : string
	{
		return $this->loginData->username;
	}

	public function getUuid() : UuidInterface
	{
		return $this->loginData->uuid;
	}

	public function getXuid() : string
	{
		return $this->loginData->xuid;
	}

	public function getAddress() : string
	{
		return $this->session->getAddress();
	}

	public function getKickReason() : string
	{
		return $this->kickReason;
	}

	public function setKickReason(string $kickReason) : void
	{
		$this->kickReason = $kickReason;
	}
}
