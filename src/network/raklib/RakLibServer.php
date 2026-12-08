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

namespace aquarelay\network\raklib;

use aquarelay\network\channel\GameChannel;
use aquarelay\network\encryption\EncryptionException;
use raklib\protocol\EncapsulatedPacket;
use raklib\server\Server;
use raklib\server\ServerSession;
use function intdiv;
use function substr;

/**
 * Encrypts, decrypts and filters game packets. The main thread only gets to see decrypted ones.
 *
 * The first byte of a message between the threads is the RakNet game packet ID or one of the constants. Other packets of
 * clients are dropped here, so they can't pretend to be one of those messages.
 */
final class RakLibServer extends Server
{
	/** To this thread: a key, it is used after the next batch. */
	public const MESSAGE_ENCRYPT = "\x01";
	/** To this thread: an encoded filter. */
	public const MESSAGE_FILTER = "\x02";
	/** To the main thread: a batch that passed the filter. */
	public const MESSAGE_PASSED = "\x03";
	/** To the main thread: the client sent something that can't be decrypted, the rest says why. */
	public const MESSAGE_CORRUPT = "\x04";

	/** @var array<int, GameChannel> */
	private array $channels = [];

	private int $threadNumber = 0;
	private int $threadCount = 1;

	public function setThread(int $number, int $count) : void
	{
		$this->threadNumber = $number;
		$this->threadCount = $count;
	}

	/**
	 * Every thread counts its sessions on its own, the main thread uses IDs which contain the number of the thread too.
	 */
	public function toGlobalId(int $sessionId) : int
	{
		return $sessionId * $this->threadCount + $this->threadNumber;
	}

	public function closeSession(int $sessionId) : void
	{
		parent::closeSession(intdiv($sessionId, $this->threadCount));
	}

	public function openSession(ServerSession $session) : void
	{
		$this->channels[$session->getInternalId()] = new GameChannel();
		parent::openSession($session);
	}

	public function closeChannel(int $sessionId) : void
	{
		unset($this->channels[$sessionId]);
	}

	public function sendEncapsulated(int $sessionId, EncapsulatedPacket $packet, bool $immediate = false) : void
	{
		$sessionId = intdiv($sessionId, $this->threadCount);
		$channel = $this->channels[$sessionId] ?? null;
		if ($channel === null || $packet->buffer === '') {
			return;
		}

		$data = substr($packet->buffer, 1);
		switch ($packet->buffer[0]) {
			case self::MESSAGE_ENCRYPT:
				$channel->enableEncryptionAfterNextBatch($data);

				return;
			case self::MESSAGE_FILTER:
				$channel->setFilter($data);

				return;
			case RakLibInterface::MCPE_RAKNET_PACKET_ID:
				$packet->buffer = RakLibInterface::MCPE_RAKNET_PACKET_ID . $channel->encrypt($data);
		}
		parent::sendEncapsulated($sessionId, $packet, $immediate);
	}

	/**
	 * Called with everything a client sends. Returns what the main thread should get, null if there is nothing for it.
	 */
	public function receive(int $sessionId, string $packet) : ?string
	{
		$channel = $this->channels[$sessionId] ?? null;
		if ($channel === null || $packet === '' || $packet[0] !== RakLibInterface::MCPE_RAKNET_PACKET_ID) {
			return null;
		}

		try {
			$payload = $channel->decrypt(substr($packet, 1));
		} catch (EncryptionException $e) {
			return self::MESSAGE_CORRUPT . $e->getMessage();
		}

		$passed = $channel->encodePassing($payload);

		return $passed !== null ? self::MESSAGE_PASSED . $passed : RakLibInterface::MCPE_RAKNET_PACKET_ID . $payload;
	}
}
