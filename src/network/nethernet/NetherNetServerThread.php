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

namespace aquarelay\network\nethernet;

use altay\netherlib\ipc\NetherLibToUserThreadMessageSender;
use altay\netherlib\ipc\UserToNetherLibThreadMessageReceiver;
use altay\netherlib\NetherNetServer;
use aquarelay\network\nethernet\ipc\PthreadsChannelReader;
use aquarelay\network\nethernet\ipc\PthreadsChannelWriter;
use aquarelay\utils\MainLogger;
use pmmp\thread\Thread;
use pmmp\thread\ThreadSafeArray;
use pocketmine\snooze\SleeperHandlerEntry;
use function dirname;
use function gc_collect_cycles;
use function gc_disable;
use function microtime;
use function serialize;
use function unserialize;
use function usleep;

class NetherNetServerThread extends Thread
{
	private const GC_INTERVAL_SECONDS = 10;

	private bool $finished = false;
	private ThreadSafeArray $mainToThread;
	private ThreadSafeArray $threadToMain;
	private string $factory;

	public function __construct(
		private MainLogger $logger,
		NetherNetServerFactory $factory,
		private SleeperHandlerEntry $sleeperEntry
	) {
		$this->factory = serialize($factory);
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

	/**
	 * Returns whether the server is gone, either because it failed to start or because it was stopped.
	 */
	public function isFinished() : bool
	{
		return $this->finished;
	}

	public function run() : void
	{
		gc_disable();

		require dirname(__DIR__, 3) . '/vendor/autoload.php';

		\GlobalLogger::set($this->logger);

		$server = null;
		try {
			/** @var NetherNetServerFactory $factory */
			$factory = unserialize($this->factory);
			$server = $factory->make($this->logger);
			$server->start(new NetherLibToUserThreadMessageSender(new PthreadsChannelWriter($this->threadToMain, $this->sleeperEntry->createNotifier())));

			$this->process($server);
		} catch (\Throwable $e) {
			$this->logger->error('NetherNet server error: ' . $e->getMessage());
			$this->logger->debug($e->getTraceAsString());
		} finally {
			$server?->shutdown();
			$this->finished = true;
		}
	}

	private function process(NetherNetServer $server) : void
	{
		$commands = new UserToNetherLibThreadMessageReceiver(new PthreadsChannelReader($this->mainToThread));
		$nextGc = microtime(true) + self::GC_INTERVAL_SECONDS;

		while (!$commands->isShutdownRequested()) {
			while ($commands->handle($server));
			$server->tick();

			// a closed connection is full of reference cycles, refcounting alone never frees it
			if (microtime(true) >= $nextGc) {
				gc_collect_cycles();
				$nextGc = microtime(true) + self::GC_INTERVAL_SECONDS;
			}

			usleep(5000);
		}
	}
}
