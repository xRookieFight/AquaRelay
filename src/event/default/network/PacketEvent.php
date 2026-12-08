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

use aquarelay\event\Cancellable;
use aquarelay\event\CancellableTrait;
use aquarelay\event\Event;
use aquarelay\network\NetworkSession;
use aquarelay\network\PacketRelay;
use aquarelay\player\Player;
use pocketmine\network\mcpe\protocol\DataPacket;
use pocketmine\network\mcpe\protocol\PacketDecodeException;

/**
 * Base class for cancellable packet events with lazy decoding. Decoding happens only when a listener calls getPacket().
 *
 * @author xRookieFight
 * @since 1.0.2
 */
abstract class PacketEvent extends Event implements Cancellable
{
	use CancellableTrait;

	private ?DataPacket $packet = null;
	private bool $packetModified = false;
	private bool $rawBufferModified = false;

	public function __construct(
		private readonly NetworkSession $session,
		private readonly int $packetId,
		private string $rawBuffer,
		private readonly int $protocolId
	) {}

	public function getSession() : NetworkSession
	{
		return $this->session;
	}

	public function getPlayer() : ?Player
	{
		return $this->session->getPlayer();
	}

	public function getPacketId() : int
	{
		return $this->packetId;
	}

	public function getRawBuffer() : string
	{
		return $this->rawBuffer;
	}

	public function setRawBuffer(string $rawBuffer) : void
	{
		$this->rawBuffer = $rawBuffer;
		$this->packet = null;
		$this->packetModified = false;
		$this->rawBufferModified = true;
	}

	public function isDecoded() : bool
	{
		return $this->packet !== null;
	}

	public function isPacketModified() : bool
	{
		return $this->packetModified;
	}

	public function isRawBufferModified() : bool
	{
		return $this->rawBufferModified;
	}

	/**
	 * Returns the decoded packet if already decoded, without triggering lazy decode.
	 */
	public function getDecodedPacket() : ?DataPacket
	{
		return $this->packet;
	}

	/**
	 * Decodes the packet on demand and caches the result. Returns null if the packet cannot be decoded.
	 */
	public function getPacket() : ?DataPacket
	{
		if ($this->packet === null) {
			try {
				$this->packet = PacketRelay::decode($this->rawBuffer, $this->protocolId);
			} catch (PacketDecodeException) {
				return null;
			}
		}

		return $this->packet;
	}

	/**
	 * Replaces the packet that will be processed and forwarded.
	 */
	public function setPacket(DataPacket $packet) : void
	{
		$this->packet = $packet;
		$this->packetModified = true;
		$this->rawBufferModified = false;
	}
}
