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
use aquarelay\utils\MainLogger;
use pmmp\thread\Thread;
use pmmp\thread\ThreadSafeArray;
use pocketmine\snooze\SleeperHandlerEntry;
use raklib\generic\SocketException;
use raklib\server\ipc\RakLibToUserThreadMessageSender;
use raklib\server\ipc\UserToRakLibThreadMessageReceiver;
use raklib\server\Server;
use raklib\server\ServerSocket;
use raklib\server\SimpleProtocolAcceptor;
use raklib\utils\ExceptionTraceCleaner;
use raklib\utils\InternetAddress;
use function dirname;
use function gc_disable;

class RakLibServerThread extends Thread
{
	private bool $running = true;
	private ThreadSafeArray $mainToThread;
	private ThreadSafeArray $threadToMain;

	public function __construct(
		private string $mainPath,
		private MainLogger $logger,
		private string $address,
		private int $port,
		private int $maxMtu,
		private int $protocolVersion,
		private int $rakServerId,
		private SleeperHandlerEntry $sleeperEntry
	) {
		$this->mainToThread = new ThreadSafeArray();
		$this->threadToMain = new ThreadSafeArray();
	}

	public function getReadBuffer() : ThreadSafeArray
	{
		return $this->threadToMain;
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
			$socket = new ServerSocket(new InternetAddress($this->address, $this->port, 4)); // IPV6 = 6 so we aren't using it for now
		} catch (SocketException $e) {
			$this->logger->error('Socket bind failed: ' . $e->getMessage());

			return;
		}

		\GlobalLogger::set($this->logger);
		$server = new Server(
			$this->rakServerId,
			$this->logger,
			$socket,
			$this->maxMtu,
			new SimpleProtocolAcceptor($this->protocolVersion),
			new UserToRakLibThreadMessageReceiver(new PthreadsChannelReader($this->mainToThread)),
			new RakLibToUserThreadMessageSender(new PthreadsChannelWriter($this->threadToMain, $this->sleeperEntry->createNotifier())),
			new ExceptionTraceCleaner($this->mainPath),
			recvMaxSplitParts: 512
		);

		while ($this->isRunningServer()) {
			$server->tickProcessor(); // sleeps on its own
		}

		$server->waitShutdown();
	}
}
