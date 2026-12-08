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
 *
 * @author xRookieFight
 * @since 1.0.2
 */
abstract class BackendThread extends Thread
{
	protected const SHUTDOWN_TIMEOUT = 2.0;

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

	public function readEvent() : ?BackendMessage
	{
		$event = $this->events->shift();

		return $event !== null ? BackendMessage::decode($event) : null;
	}

	protected function readCommand() : ?BackendMessage
	{
		$command = $this->commands->shift();

		return $command !== null ? BackendMessage::decode($command) : null;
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
