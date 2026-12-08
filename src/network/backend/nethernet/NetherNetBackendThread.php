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

namespace aquarelay\network\backend\nethernet;

use altay\netherlib\NetherNetServer;
use altay\netherlib\ServerData;
use aquarelay\network\backend\BackendMessage;
use aquarelay\network\backend\BackendThread;
use aquarelay\network\NetworkException;
use aquarelay\utils\MainLogger;
use pocketmine\snooze\SleeperHandlerEntry;
use function count;
use function extension_loaded;
use function file_put_contents;
use function gc_collect_cycles;
use function microtime;
use function random_int;
use function str_contains;
use function sys_get_temp_dir;
use function tempnam;
use function trim;
use function unlink;
use const PHP_INT_MAX;

/**
 * Dials backends over NetherNet, all connections share one transport.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class NetherNetBackendThread extends BackendThread
{
	private const HANDSHAKE_TIMEOUT_SECONDS = 15;
	private const TICK_MICROSECONDS = 5_000;
	private const IDLE_TICK_MICROSECONDS = 100_000;
	private const GC_INTERVAL_SECONDS = 10;

	/**
	 * @param string $privateKey backends compare the key that signs the connection with the one in the login, so both have to be ours
	 */
	public function __construct(
		MainLogger $logger,
		SleeperHandlerEntry $sleeperEntry,
		private string $privateKey,
		private bool $verboseLogging,
		private int $handshakeTimeout = self::HANDSHAKE_TIMEOUT_SECONDS
	) {
		parent::__construct($logger, $sleeperEntry);
	}

	protected function wakeUp() : void
	{
		$this->commands->synchronized(fn() => $this->commands->notify());
	}

	protected function process(\Closure $emit) : void
	{
		$listener = new NetherNetBackendListener($emit);
		$server = null;
		$nextGc = 0.0;

		try {
			for (;;) {
				while (($command = $this->readCommand()) !== null) {
					if ($command->type === BackendMessage::SHUTDOWN) {
						return;
					}
					if ($command->type === BackendMessage::OPEN) {
						try {
							$server ??= $this->createServer($listener);
							$listener->add($command->connectionId, $this->dial($server, $command));
						} catch (\Exception $e) {
							$emit(new BackendMessage(BackendMessage::CLOSE, $command->connectionId, $e->getMessage()));
						}
						continue;
					}

					$sessionId = $listener->getSessionId($command->connectionId);
					if ($sessionId === null) {
						continue;
					}
					if ($command->type === BackendMessage::PACKET) {
						$server?->sendPacket($sessionId, $command->data, true);
					} else {
						$listener->remove($sessionId);
						$server?->closeSession($sessionId);
					}
				}

				$server?->tick();

				// a closed connection is full of reference cycles, refcounting alone never frees it
				if (microtime(true) >= $nextGc) {
					gc_collect_cycles();
					$nextGc = microtime(true) + self::GC_INTERVAL_SECONDS;
				}

				$wait = $listener->isEmpty() ? self::IDLE_TICK_MICROSECONDS : self::TICK_MICROSECONDS;
				$this->commands->synchronized(function () use ($wait) : void {
					if (count($this->commands) === 0) {
						$this->commands->wait($wait);
					}
				});
			}
		} finally {
			$server?->shutdown();
		}
	}

	private function dial(NetherNetServer $server, BackendMessage $command) : int
	{
		[$host, $port] = $command->getAddress();
		$host = trim($host, '[]');
		if (str_contains($host, ':')) {
			$host = "[$host]";
		}

		return $server->dialEndpoint("http://$host:$port")->getId();
	}

	private function createServer(NetherNetBackendListener $listener) : NetherNetServer
	{
		if (!extension_loaded('datachannel')) {
			throw new NetworkException('The datachannel PHP extension is required to connect over NetherNet');
		}

		$keyPath = tempnam(sys_get_temp_dir(), 'aquarelay');
		if ($keyPath === false) {
			throw new NetworkException('Failed to create a temporary file for the identity key');
		}

		try {
			if (file_put_contents($keyPath, $this->privateKey) === false) {
				throw new NetworkException("Failed to write the identity key to $keyPath");
			}

			$server = new NetherNetServer(
				$this->logger,
				random_int(1, PHP_INT_MAX),
				new ServerData(),
				port: 0,
				identityKeyPath: $keyPath,
				verboseLogging: $this->verboseLogging
			);
			$server->setHandshakeTimeout($this->handshakeTimeout);
			$server->start($listener);
			$listener->setServer($server);
		} finally {
			@unlink($keyPath);
		}

		return $server;
	}
}
