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

use aquarelay\network\raklib\ipc\PthreadsChannelWriter;
use raklib\protocol\EncapsulatedPacket;
use raklib\server\ipc\UserToRakLibThreadMessageSender;
use function array_map;
use function count;

/**
 * Sends messages about a session to the thread it lives on, and everything else to all of them.
 *
 * @see RakLibServer::toGlobalId() for what a session ID looks like
 */
final class RakLibThreadPool extends UserToRakLibThreadMessageSender
{
	/** @var list<UserToRakLibThreadMessageSender> */
	private readonly array $senders;

	/**
	 * @param non-empty-list<RakLibServerThread> $threads
	 */
	public function __construct(array $threads)
	{
		$this->senders = array_map(
			static fn(RakLibServerThread $thread) => new UserToRakLibThreadMessageSender(new PthreadsChannelWriter($thread->getWriteBuffer(), $thread->getWaker()->wakeUp(...))),
			$threads
		);
	}

	public function sendEncapsulated(int $sessionId, EncapsulatedPacket $packet, bool $immediate = false) : void
	{
		$this->senders[$sessionId % count($this->senders)]->sendEncapsulated($sessionId, $packet, $immediate);
	}

	public function closeSession(int $sessionId) : void
	{
		$this->senders[$sessionId % count($this->senders)]->closeSession($sessionId);
	}

	public function sendRaw(string $address, int $port, string $payload) : void
	{
		$this->senders[0]->sendRaw($address, $port, $payload);
	}

	public function setName(string $name) : void
	{
		foreach ($this->senders as $sender) {
			$sender->setName($name);
		}
	}

	public function setPortCheck(bool $value) : void
	{
		foreach ($this->senders as $sender) {
			$sender->setPortCheck($value);
		}
	}

	public function setPacketsPerTickLimit(int $limit) : void
	{
		foreach ($this->senders as $sender) {
			$sender->setPacketsPerTickLimit($limit);
		}
	}

	public function blockAddress(string $address, int $timeout) : void
	{
		foreach ($this->senders as $sender) {
			$sender->blockAddress($address, $timeout);
		}
	}

	public function unblockAddress(string $address) : void
	{
		foreach ($this->senders as $sender) {
			$sender->unblockAddress($address);
		}
	}

	public function addRawPacketFilter(string $regex) : void
	{
		foreach ($this->senders as $sender) {
			$sender->addRawPacketFilter($regex);
		}
	}
}
