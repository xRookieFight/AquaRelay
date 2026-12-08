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

namespace aquarelay\network\backend;

use aquarelay\network\channel\GameChannel;
use pmmp\thread\Thread;
use pocketmine\snooze\SleeperHandler;
use pocketmine\snooze\SleeperHandlerEntry;
use function count;

/**
 * The main thread's side of a backend thread, which starts with the first connection.
 */
final class BackendTransport
{
	private const MAX_EVENTS_PER_RUN = 100;

	private readonly SleeperHandlerEntry $sleeperEntry;
	private ?BackendThread $thread = null;
	private bool $shuttingDown = false;

	/** @var array<int, BackendConnection> */
	private array $connections = [];
	private int $nextId = 1;

	/**
	 * @param \Closure(SleeperHandlerEntry) : BackendThread $createThread
	 */
	public function __construct(
		SleeperHandler $sleeper,
		private readonly \Closure $createThread,
		private readonly ?\Logger $logger = null,
		private readonly bool $encryptsGamePackets = true
	) {
		$this->sleeperEntry = $sleeper->addNotifier($this->processEvents(...));
	}

	public function encryptsGamePackets() : bool
	{
		return $this->encryptsGamePackets;
	}

	public function getConnectionCount() : int
	{
		return count($this->connections);
	}

	/**
	 * Returns the ID of the new connection.
	 */
	public function open(BackendConnection $connection, string $host, int $port) : int
	{
		$id = $this->nextId++;
		$this->connections[$id] = $connection;
		$this->getThread()->command(BackendMessage::connect($id, $host, $port));

		return $id;
	}

	public function send(int $connectionId, string $payload) : void
	{
		if (isset($this->connections[$connectionId])) {
			$this->thread?->command(new BackendMessage(BackendMessage::PACKET, $connectionId, $payload));
		}
	}

	/**
	 * Encrypts everything that is sent or received from now on.
	 */
	public function enableEncryption(int $connectionId, string $key) : void
	{
		if (isset($this->connections[$connectionId])) {
			$this->thread?->command(new BackendMessage(BackendMessage::ENCRYPT, $connectionId, $key));
		}
	}

	/**
	 * @param string $filter what GameChannel::encodeFilter() returned
	 */
	public function setFilter(int $connectionId, string $filter) : void
	{
		if (isset($this->connections[$connectionId])) {
			$this->thread?->command(new BackendMessage(BackendMessage::FILTER, $connectionId, $filter));
		}
	}

	/**
	 * Hangs up after everything that was sent before has arrived.
	 */
	public function close(int $connectionId) : void
	{
		if (isset($this->connections[$connectionId])) {
			unset($this->connections[$connectionId]);
			$this->thread?->command(new BackendMessage(BackendMessage::CLOSE, $connectionId));
		}
	}

	public function shutdown() : void
	{
		$this->shuttingDown = true;
		$this->connections = [];
		$this->thread?->command(new BackendMessage(BackendMessage::SHUTDOWN, 0));
		$this->thread?->join();
		$this->thread = null;
	}

	private function getThread() : BackendThread
	{
		if ($this->thread === null) {
			$this->shuttingDown = false;
			$this->thread = ($this->createThread)($this->sleeperEntry);
			$this->thread->start(Thread::INHERIT_NONE);
		}

		return $this->thread;
	}

	private function processEvents() : void
	{
		$thread = $this->thread;
		if ($thread === null) {
			return;
		}

		// checked first, so that the last events of a dying thread still get through
		$finished = $thread->isFinished();

		$events = $thread->readEvents(self::MAX_EVENTS_PER_RUN);

		foreach ($events as $event) {
			$connection = $this->connections[$event->connectionId] ?? null;
			switch ($event->type) {
				case BackendMessage::OPEN:
					$connection?->onOpen();
					break;
				case BackendMessage::PACKET:
					$connection?->onPayload($event->data);
					break;
				case BackendMessage::PASSED:
					[$filterId, , $payload] = GameChannel::decodePassing($event->data);
					$connection?->onPassedPayload($payload, $filterId);
					break;
				case BackendMessage::CLOSE:
					unset($this->connections[$event->connectionId]);
					$connection?->onClose($event->data);
					break;
			}
		}

		// busy backends must not keep us from reading what the players send, the rest has to wait for the next run
		if (count($events) === self::MAX_EVENTS_PER_RUN) {
			$this->sleeperEntry->createNotifier()->wakeupSleeper();

			return;
		}

		if ($finished) {
			$crash = $thread->getCrashMessage();
			$thread->join();
			$this->thread = null;

			if (!$this->shuttingDown) {
				$reason = $crash !== null
					? "Backend thread crashed: $crash"
					: 'Backend thread stopped unexpectedly';
				$this->logger?->error($reason);
			} else {
				$reason = 'The connection thread stopped';
			}

			$connections = $this->connections;
			$this->connections = [];
			foreach ($connections as $connection) {
				$connection->onClose($reason);
			}
		}
	}
}
