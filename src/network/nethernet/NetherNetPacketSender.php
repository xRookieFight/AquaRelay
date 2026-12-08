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

namespace aquarelay\network\nethernet;

use aquarelay\network\PacketSender;

class NetherNetPacketSender implements PacketSender
{
	private bool $isClosed = false;

	public function __construct(
		private int $sessionId,
		private NetherNetInterface $interface
	) {}

	public function sendPacket(string $payload, bool $immediate, ?int $receiptId) : void
	{
		if (!$this->isClosed) {
			$this->interface->sendPacket($this->sessionId, $payload, $immediate, $receiptId);
		}
	}

	public function sendRawPacket(string $buffer) : void
	{
		if (!$this->isClosed) {
			$this->interface->sendPacket($this->sessionId, $buffer);
		}
	}

	public function enableEncryption(string $key) : void
	{
		throw new \LogicException('NetherNet has an encrypted connection already');
	}

	public function setFilter(string $filter) : void {}

	public function close() : void
	{
		if (!$this->isClosed) {
			$this->isClosed = true;
			$this->interface->close($this->sessionId);
		}
	}
}
