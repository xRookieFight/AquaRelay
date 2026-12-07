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

namespace aquarelay\network\nethernet\client;

use aquarelay\network\BackendClient;
use aquarelay\network\BackendHandshakeTrait;
use aquarelay\player\Player;

final class BackendNetherClient implements BackendClient
{
	use BackendHandshakeTrait;

	private ?int $sessionId = null;

	public function __construct(
		private string $host,
		private int $port,
		private NetherNetClientManager $manager,
		Player $player
	) {
		$this->player = $player;
	}

	public function connect() : void
	{
		try {
			$this->sessionId = $this->manager->dial($this, $this->host, $this->port);
		} catch (\Throwable $e) {
			$this->onSessionClose($e->getMessage());
		}
	}

	/**
	 * Does nothing, the manager ticks the transport all backend connections share.
	 */
	public function tick() : void {}

	public function close() : void
	{
		if ($this->closed) {
			return;
		}
		$this->closed = true;
		if ($this->sessionId !== null) {
			$this->manager->close($this->sessionId);
		}
	}

	public function disconnect() : void
	{
		$this->close();
	}

	protected function sendGamePayload(string $payload) : void
	{
		if (!$this->closed && $this->sessionId !== null) {
			$this->manager->sendPacket($this->sessionId, $payload);
		}
	}

	public function onSessionOpen() : void
	{
		$this->startGameHandshake();
	}

	public function onPacketReceive(string $payload) : void
	{
		if ($this->closed) {
			return;
		}

		try {
			$this->handleGamePayload($payload);
		} catch (\Throwable $e) {
			$this->player->getNetworkSession()->getLogger()->logException($e);
		}
	}

	public function onSessionClose(string $reason) : void
	{
		if ($this->closed) {
			return;
		}
		$this->closed = true;

		// the packet handler already looked for a fallback if the backend said goodbye first
		if (!$this->kicked) {
			$this->player->getNetworkSession()->getLogger()->warning("Lost connection to backend '{$this->player->getBackendServer()?->getName()}': $reason");
			$this->player->tryFallbackOrDisconnect();
		}
	}
}
