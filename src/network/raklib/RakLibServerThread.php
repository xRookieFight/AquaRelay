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

use aquarelay\network\raklib\ipc\PthreadsChannelReader;
use aquarelay\network\raklib\ipc\PthreadsChannelWriter;
use aquarelay\network\SocketWaker;
use aquarelay\utils\MainLogger;
use pmmp\thread\Thread;
use pmmp\thread\ThreadSafeArray;
use pocketmine\snooze\SleeperHandlerEntry;
use raklib\generic\SocketException;
use raklib\server\ipc\RakLibToUserThreadMessageSender;
use raklib\server\ipc\UserToRakLibThreadMessageReceiver;
use raklib\server\Server;
use raklib\server\ServerEventSource;
use raklib\server\ServerSocket;
use raklib\server\SimpleProtocolAcceptor;
use raklib\utils\ExceptionTraceCleaner;
use raklib\utils\InternetAddress;
use function dirname;
use function gc_disable;
use function in_array;
use function max;
use function microtime;
use function socket_close;
use function socket_select;

class RakLibServerThread extends Thread
{
	private const TICK_INTERVAL = 0.01;
	private const MAX_EVENTS_PER_RUN = 100;

	private bool $running = true;
	private ThreadSafeArray $mainToThread;
	private SocketWaker $waker;

	public function __construct(
		private string $mainPath,
		private MainLogger $logger,
		private string $address,
		private int $port,
		private int $maxMtu,
		private int $protocolVersion,
		private int $rakServerId,
		private SleeperHandlerEntry $sleeperEntry,
		private ThreadSafeArray $threadToMain,
		private int $threadNumber,
		private int $threadCount
	) {
		$this->mainToThread = new ThreadSafeArray();
		$this->waker = new SocketWaker();
	}

	public function getWaker() : SocketWaker
	{
		return $this->waker;
	}

	public function getWriteBuffer() : ThreadSafeArray
	{
		return $this->mainToThread;
	}

	public function stop() : void
	{
		$this->running = false;
	}

	/**
	 * @phpstan-impure the main thread changes it
	 */
	private function isRunningServer() : bool
	{
		return $this->running;
	}

	public function run() : void
	{
		gc_disable();

		require dirname(__DIR__, 3) . '/vendor/autoload.php';

		try {
			$address = new InternetAddress($this->address, $this->port, 4); // IPV6 = 6 so we aren't using it for now
			$socket = $this->threadCount > 1 ? new SharedServerSocket($address) : new ServerSocket($address);
		} catch (SocketException $e) {
			$this->logger->error('Socket bind failed: ' . $e->getMessage());

			return;
		}

		\GlobalLogger::set($this->logger);
		$eventSource = new UserToRakLibThreadMessageReceiver(new PthreadsChannelReader($this->mainToThread));
		$listener = new RakLibServerListener(
			new RakLibToUserThreadMessageSender(new PthreadsChannelWriter($this->threadToMain, $this->sleeperEntry->createNotifier()->wakeupSleeper(...)))
		);
		$server = new RakLibServer(
			$this->rakServerId,
			$this->logger,
			$socket,
			$this->maxMtu,
			new SimpleProtocolAcceptor($this->protocolVersion),
			$eventSource,
			$listener,
			new ExceptionTraceCleaner($this->mainPath),
			recvMaxSplitParts: 512
		);
		$server->setThread($this->threadNumber, $this->threadCount);
		$listener->setServer($server);

		$wakeSocket = $this->waker->createSocket();
		$this->process($server, $eventSource, $socket->getSocket(), $wakeSocket);

		$server->waitShutdown();
		socket_close($wakeSocket);
	}

	/**
	 * Does the same as Server::tickProcessor(), but that one always sleeps for the rest of a tick and lets packets wait.
	 */
	private function process(Server $server, ServerEventSource $eventSource, \Socket $socket, \Socket $wakeSocket) : void
	{
		$receivePacket = \Closure::bind(fn() : bool => $this->receivePacket(), $server, Server::class);
		$tick = \Closure::bind(fn() => $this->tick(), $server, Server::class);

		$nextTick = microtime(true);
		while ($this->isRunningServer()) {
			$ready = [$socket, $wakeSocket];
			$write = $except = null;
			$wait = max(0, (int) (($nextTick - microtime(true)) * 1_000_000));
			if (@socket_select($ready, $write, $except, 0, $wait) === false) {
				$ready = [];
			}
			$this->waker->reset($wakeSocket, in_array($wakeSocket, $ready, true));

			do {
				$hasMessages = $hasPackets = true;
				for ($i = 0; $i < self::MAX_EVENTS_PER_RUN && $hasMessages; ++$i) {
					$hasMessages = $eventSource->process($server);
				}
				for ($i = 0; $i < self::MAX_EVENTS_PER_RUN && $hasPackets; ++$i) {
					$hasPackets = $receivePacket();
				}
				// acknowledgements leave with the tick, clients send everything again if those take too long
			} while (($hasMessages || $hasPackets) && microtime(true) < $nextTick);

			$now = microtime(true);
			if ($now >= $nextTick) {
				$tick();
				$nextTick = $now + self::TICK_INTERVAL;
			}
		}
	}
}
