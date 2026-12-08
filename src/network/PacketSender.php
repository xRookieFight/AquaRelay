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

interface PacketSender
{
	public function sendPacket(string $payload, bool $immediate, ?int $receiptId) : void;

	public function sendRawPacket(string $buffer) : void;

	/**
	 * Encrypts everything that is received or sent after the next packet.
	 */
	public function enableEncryption(string $key) : void;

	/**
	 * Sets the filter for received batches, transports are free to ignore it.
	 *
	 * @param string $filter what GameChannel::encodeFilter() returned
	 */
	public function setFilter(string $filter) : void;

	public function close() : void;
}
