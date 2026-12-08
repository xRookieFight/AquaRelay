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
use aquarelay\network\encryption\EncryptionException;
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

	/**
	 * Only used by the thread itself, static properties are not shared.
	 *
	 * @var array<int, GameChannel>
	 */
	private static array $channels = [];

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
	 * Reads until the queue is empty, including commands that arrive in the meantime. Only the ones the transport has to
	 * know about are returned, and packets are encrypted already.
	 *
	 * @return \Generator<int, BackendMessage, void, void>
	 */
	protected function readCommands() : \Generator
	{
		// shift() gets slower the longer the queue is, chunk() doesn't
		while (($commands = $this->commands->chunk(self::COMMAND_CHUNK_SIZE)) !== []) {
			foreach ($commands as $command) {
				$message = BackendMessage::decode($command);
				$id = $message->connectionId;

				switch ($message->type) {
					case BackendMessage::OPEN:
						self::$channels[$id] = new GameChannel();
						break;
					case BackendMessage::PACKET:
						if (isset(self::$channels[$id])) {
							$message = new BackendMessage(BackendMessage::PACKET, $id, self::$channels[$id]->encrypt($message->data));
						}
						break;
					case BackendMessage::CLOSE:
						unset(self::$channels[$id]);
						break;
					case BackendMessage::ENCRYPT:
						(self::$channels[$id] ?? null)?->enableEncryption($message->data);
						continue 2;
					case BackendMessage::FILTER:
						(self::$channels[$id] ?? null)?->setFilter($message->data);
						continue 2;
				}

				yield $message;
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

	/**
	 * @throws EncryptionException if the backend sent garbage
	 */
	private function emit(BackendMessage $message, SleeperNotifier $notifier) : void
	{
		$id = $message->connectionId;
		if ($message->type === BackendMessage::CLOSE) {
			unset(self::$channels[$id]);
		} elseif ($message->type === BackendMessage::PACKET && isset(self::$channels[$id])) {
			$payload = self::$channels[$id]->decrypt($message->data);
			$passed = self::$channels[$id]->encodePassing($payload);
			$message = $passed !== null
				? new BackendMessage(BackendMessage::PASSED, $id, $passed)
				: new BackendMessage(BackendMessage::PACKET, $id, $payload);
		}

		$this->events[] = $message->encode();
		$notifier->wakeupSleeper();
	}
}
