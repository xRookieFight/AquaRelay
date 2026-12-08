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
use aquarelay\network\NetworkException;
use aquarelay\utils\MainLogger;
use pocketmine\snooze\SleeperHandlerEntry;
use function microtime;
use function socket_bind;
use function socket_close;
use function socket_create;
use function socket_getsockname;
use function socket_recv;
use function socket_select;
use function socket_sendto;
use function socket_set_nonblock;
use const AF_INET;
use const SOCK_DGRAM;
use const SOL_UDP;

/**
 * @author xRookieFight
 * @since 1.0.2
 */
final class RakNetBackendThread extends BackendThread
{
	private const UPDATE_INTERVAL = 0.01;
	private const IDLE_WAIT_MICROSECONDS = 500_000;

	/** Only used by the thread that queues the commands, static properties are not shared. */
	private static ?\Socket $wakeSender = null;

	private ?int $wakePort = null;
	private bool $wakePending = false;

	public function __construct(
		MainLogger $logger,
		SleeperHandlerEntry $sleeperEntry,
		private float $connectTimeout = 10.0
	) {
		parent::__construct($logger, $sleeperEntry);
	}

	/**
	 * The thread sleeps until one of its sockets has something to read, so that is how it has to be woken up.
	 */
	protected function wakeUp() : void
	{
		$port = $this->wakePort;
		if ($port === null || $this->wakePending) {
			return;
		}
		$this->wakePending = true;

		if (self::$wakeSender === null) {
			$socket = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
			if ($socket === false) {
				return;
			}
			self::$wakeSender = $socket;
		}
		@socket_sendto(self::$wakeSender, "\x00", 1, 0, '127.0.0.1', $port);
	}

	protected function process(\Closure $emit) : void
	{
		$wakeSocket = $this->createWakeSocket();

		/** @var array<int, RakNetBackendClient> $clients */
		$clients = [];
		$shutdownDeadline = null;
		$nextUpdate = 0.0;
		$wait = 0; // commands from before the wake up socket existed are already there

		try {
			while ($shutdownDeadline === null || ($clients !== [] && microtime(true) < $shutdownDeadline)) {
				$ready = ['wake' => $wakeSocket];
				foreach ($clients as $id => $client) {
					$ready[$id] = $client->getSocket();
				}
				$write = $except = null;
				if (@socket_select($ready, $write, $except, 0, $wait) === false) {
					$ready = [];
				}

				if (isset($ready['wake'])) {
					while (@socket_recv($wakeSocket, $ignored, 1, 0) !== false);
					unset($ready['wake']);
				}
				// has to happen before reading, a command queued after that wakes us up again
				$this->wakePending = false;

				while (($command = $this->readCommand()) !== null) {
					if ($command->type === BackendMessage::SHUTDOWN) {
						$shutdownDeadline = microtime(true) + self::SHUTDOWN_TIMEOUT;
						foreach ($clients as $client) {
							$client->disconnect();
						}
					} else {
						$this->handleCommand($command, $clients, $emit);
					}
				}

				// everybody gets a turn now and then, for retransmissions and for sockets select can't handle
				$now = microtime(true);
				if ($now >= $nextUpdate) {
					$nextUpdate = $now + self::UPDATE_INTERVAL;
					$ready = $clients;
				}
				foreach ($ready as $id => $_) {
					if (isset($clients[$id])) {
						$this->withClient($id, $clients, $emit, static fn(RakNetBackendClient $client) => $client->tick());
					}
				}
				$wait = $clients === [] ? self::IDLE_WAIT_MICROSECONDS : (int) (self::UPDATE_INTERVAL * 1_000_000);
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

	private function createWakeSocket() : \Socket
	{
		$socket = socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
		if ($socket === false || !socket_bind($socket, '127.0.0.1') || !socket_getsockname($socket, $address, $port)) {
			throw new NetworkException('Failed to create the wake up socket');
		}
		socket_set_nonblock($socket);
		$this->wakePort = $port;

		return $socket;
	}
}
