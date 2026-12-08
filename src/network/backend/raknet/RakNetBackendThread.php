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

namespace aquarelay\network\backend\raknet;

use aquarelay\network\backend\BackendMessage;
use aquarelay\network\backend\BackendThread;
use aquarelay\network\SocketWaker;
use aquarelay\utils\MainLogger;
use pocketmine\snooze\SleeperHandlerEntry;
use function array_diff_key;
use function array_intersect_key;
use function array_map;
use function count;
use function microtime;
use function socket_close;
use function socket_select;

final class RakNetBackendThread extends BackendThread
{
	private const POLL_INTERVAL = 0.01;
	private const UPDATE_INTERVAL = 0.1;
	private const IDLE_WAIT_MICROSECONDS = 500_000;

	private SocketWaker $waker;

	public function __construct(
		MainLogger $logger,
		SleeperHandlerEntry $sleeperEntry,
		private float $connectTimeout = 10.0
	) {
		parent::__construct($logger, $sleeperEntry);
		$this->waker = new SocketWaker();
	}

	protected function wakeUp() : void
	{
		$this->waker->wakeUp();
	}

	protected function process(\Closure $emit) : void
	{
		$wakeSocket = $this->waker->createSocket();

		/** @var array<int, RakNetBackendClient> $clients */
		$clients = [];
		/** @var array<int, \Socket> $sockets of all clients, emptied when there is a new one */
		$sockets = [];
		/** @var array<int, RakNetBackendClient> $polled clients select never told us about, it ignores sockets with a high number */
		$polled = [];
		$shutdownDeadline = null;
		$nextPoll = 0.0;
		$nextUpdate = 0.0;
		$wait = 0; // commands from before the wake up socket existed are already there

		try {
			while ($shutdownDeadline === null || ($clients !== [] && microtime(true) < $shutdownDeadline)) {
				if (count($sockets) !== count($clients)) {
					$sockets = array_map(static fn(RakNetBackendClient $client) => $client->getSocket(), $clients);
				}
				$ready = $sockets;
				$ready['wake'] = $wakeSocket;
				$write = $except = null;
				if (@socket_select($ready, $write, $except, 0, $wait) === false) {
					$ready = [];
				}

				$this->waker->reset($wakeSocket, isset($ready['wake']));
				unset($ready['wake']);
				$polled = array_diff_key($polled, $ready);

				foreach ($this->readCommands() as $command) {
					if ($command->type === BackendMessage::SHUTDOWN) {
						$shutdownDeadline = microtime(true) + self::SHUTDOWN_TIMEOUT;
						foreach ($clients as $client) {
							$client->disconnect();
						}
					} else {
						$this->handleCommand($command, $clients, $emit);
						if ($command->type !== BackendMessage::PACKET && isset($clients[$command->connectionId])) {
							$polled[$command->connectionId] = $clients[$command->connectionId];
							$sockets = [];
						}
					}
				}

				// everybody gets a turn now and then, for retransmissions and timeouts
				$now = microtime(true);
				if ($now >= $nextUpdate) {
					$nextUpdate = $now + self::UPDATE_INTERVAL;
					$ready = $clients;
				} elseif ($now >= $nextPoll) {
					$nextPoll = $now + self::POLL_INTERVAL;
					$ready += $polled;
				}
				foreach ($ready as $id => $_) {
					if (isset($clients[$id])) {
						$this->withClient($id, $clients, $emit, static fn(RakNetBackendClient $client) => $client->tick());
					}
				}
				$polled = array_intersect_key($polled, $clients);
				$wait = $clients === [] ? self::IDLE_WAIT_MICROSECONDS : (int) (self::POLL_INTERVAL * 1_000_000);
			}
		} finally {
			foreach ($clients as $client) {
				$client->destroy();
			}
			@socket_close($wakeSocket);
		}
	}

	/**
	 * @param array<int, RakNetBackendClient>  $clients
	 * @param \Closure(BackendMessage) : void  $emit
	 */
	private function handleCommand(BackendMessage $command, array &$clients, \Closure $emit) : void
	{
		$id = $command->connectionId;

		if ($command->type === BackendMessage::OPEN) {
			[$host, $port] = $command->getAddress();
			try {
				$clients[$id] = new RakNetBackendClient(
					$this->logger,
					$host,
					$port,
					static fn() => $emit(new BackendMessage(BackendMessage::OPEN, $id)),
					static fn(string $payload) => $emit(new BackendMessage(BackendMessage::PACKET, $id, $payload)),
					$this->connectTimeout
				);
			} catch (\Exception $e) {
				$emit(new BackendMessage(BackendMessage::CLOSE, $id, $e->getMessage()));
			}
		} elseif (isset($clients[$id])) {
			$this->withClient($id, $clients, $emit, static function (RakNetBackendClient $client) use ($command) : bool {
				if ($command->type === BackendMessage::PACKET) {
					$client->sendPayload($command->data);
				} else {
					$client->disconnect();
				}

				return true;
			});
		}
	}

	/**
	 * Does something with a client and removes it if it is done or broken.
	 *
	 * @param array<int, RakNetBackendClient>      $clients
	 * @param \Closure(BackendMessage) : void      $emit
	 * @param \Closure(RakNetBackendClient) : bool $action
	 */
	private function withClient(int $id, array &$clients, \Closure $emit, \Closure $action) : void
	{
		try {
			if ($action($clients[$id])) {
				return;
			}
			$reason = 'Disconnected';
		} catch (\Throwable $e) {
			$reason = $e->getMessage();
		}
		$clients[$id]->destroy();
		unset($clients[$id]);
		$emit(new BackendMessage(BackendMessage::CLOSE, $id, $reason));
	}
}
