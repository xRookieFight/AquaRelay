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

use aquarelay\utils\MainLogger;
use pmmp\thread\Thread;
use pmmp\thread\ThreadSafeArray;
use pocketmine\snooze\SleeperHandlerEntry;
use pocketmine\snooze\SleeperNotifier;
use function dirname;
use function gc_disable;

/**
 * Holds the connections to all backends of one transport. The main thread talks to it with BackendMessage.
 */
abstract class BackendThread extends Thread
{
	protected const SHUTDOWN_TIMEOUT = 2.0;
	private const COMMAND_CHUNK_SIZE = 100;

	private bool $finished = false;
	private ?string $crashMessage = null;
	protected ThreadSafeArray $commands;
	private ThreadSafeArray $events;

	public function __construct(
		protected MainLogger $logger,
		private SleeperHandlerEntry $sleeperEntry
	) {
		$this->commands = new ThreadSafeArray();
		$this->events = new ThreadSafeArray();
	}

	/**
	 * Called by the main thread after it queued a command.
	 */
	abstract protected function wakeUp() : void;

	/**
	 * Runs until a shutdown command arrives.
	 *
	 * @param \Closure(BackendMessage) : void $emit
	 */
	abstract protected function process(\Closure $emit) : void;

	public function command(BackendMessage $message) : void
	{
		$this->commands[] = $message->encode();
		$this->wakeUp();
	}

	/**
	 * Takes up to $limit events off the queue.
	 *
	 * @return list<BackendMessage>
	 */
	public function readEvents(int $limit) : array
	{
		$events = [];
		foreach ($this->events->chunk($limit) as $event) {
			$events[] = BackendMessage::decode($event);
		}

		return $events;
	}

	/**
	 * Reads until the queue is empty, including commands that arrive in the meantime.
	 *
	 * @return \Generator<int, BackendMessage, void, void>
	 */
	protected function readCommands() : \Generator
	{
		// shift() gets slower the longer the queue is, chunk() doesn't
		while (($commands = $this->commands->chunk(self::COMMAND_CHUNK_SIZE)) !== []) {
			foreach ($commands as $command) {
				yield BackendMessage::decode($command);
			}
		}
	}

	/**
	 * @phpstan-impure the thread itself changes it
	 */
	public function isFinished() : bool
	{
		return $this->finished;
	}

	/**
	 * @phpstan-impure the thread itself changes it
	 */
	public function getCrashMessage() : ?string
	{
		return $this->crashMessage;
	}

	public function run() : void
	{
		gc_disable();

		require dirname(__DIR__, 3) . '/vendor/autoload.php';

		\GlobalLogger::set($this->logger);

		$notifier = $this->sleeperEntry->createNotifier();
		try {
			$this->process(fn(BackendMessage $message) => $this->emit($message, $notifier));
		} catch (\Throwable $e) {
			$this->crashMessage = $e->getMessage();
			$this->logger->error('Backend connections failed: ' . $e->getMessage());
			$this->logger->logException($e);
		} finally {
			$this->finished = true;
			$notifier->wakeupSleeper();
		}
	}

	private function emit(BackendMessage $message, SleeperNotifier $notifier) : void
	{
		$this->events[] = $message->encode();
		$notifier->wakeupSleeper();
	}
}
