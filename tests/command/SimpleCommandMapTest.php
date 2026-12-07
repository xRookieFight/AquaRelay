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

namespace aquarelay\command;

use aquarelay\command\builder\CommandBuilder;
use aquarelay\command\sender\CommandSender;
use aquarelay\event\default\command\CommandEvent;
use aquarelay\event\HandlerList;
use aquarelay\event\Listener;
use aquarelay\ProxyServer;
use PHPUnit\Framework\TestCase;

/**
 * Tests for SimpleCommandMap dispatch, CommandEvent, and error isolation.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class SimpleCommandMapTest extends TestCase
{
	protected function setUp() : void
	{
		HandlerList::unregisterAll();
	}

	protected function tearDown() : void
	{
		HandlerList::unregisterAll();
	}

	private function makeSender(array &$messages) : CommandSender
	{
		$serverStub = $this->createStub(ProxyServer::class);
		return new class($messages, $serverStub) implements CommandSender {
			/** @param list<string> $messages */
			public function __construct(
				private array &$messages,
				private ProxyServer $server
			) {}

			public function sendMessage(string $message) : void
			{
				$this->messages[] = $message;
			}

			public function getName() : string
			{
				return 'Tester';
			}

			public function getServer() : ProxyServer
			{
				return $this->server;
			}

			public function hasPermission(string $permission) : bool
			{
				return true;
			}
		};
	}

	public function testCommandEventFiredAndCancellable() : void
	{
		$command = new class extends Command {
			public bool $executed = false;

			public function getBuilder() : CommandBuilder
			{
				return new CommandBuilder('ping', 'Ping command');
			}

			public function execute(CommandSender $sender, string $label, array $args) : bool
			{
				$this->executed = true;
				return true;
			}
		};

		$map = new SimpleCommandMap();
		$map->register($command);

		$captured = null;
		$cancel = true;
		HandlerList::register(new class($captured, $cancel) implements Listener {
			public function __construct(
				private ?CommandEvent &$captured,
				private bool &$cancel
			) {}

			public function onCommand(CommandEvent $event) : void
			{
				$this->captured = $event;
				if ($this->cancel) {
					$event->setCancelled(true);
				}
			}
		});

		$messages = [];
		$sender = $this->makeSender($messages);

		self::assertFalse($map->dispatch($sender, '/ping one two'));
		self::assertFalse($command->executed);
		self::assertInstanceOf(CommandEvent::class, $captured);
		self::assertSame('ping', $captured->getCommand());
		self::assertSame(['one', 'two'], $captured->getArgs());
		self::assertSame($sender, $captured->getSender());

		$cancel = false;
		self::assertTrue($map->dispatch($sender, '/ping one two'));
		self::assertTrue($command->executed);
	}
	public function testExceptionInCommandIsLoggedAndIsolated() : void
	{
		$loggedErrors = [];
		$loggedExceptions = [];
		$logger = new class($loggedErrors, $loggedExceptions) extends \SimpleLogger {
			/**
			 * @param list<string>     $errors
			 * @param list<\Throwable> $exceptions
			 */
			public function __construct(
				private array &$errors,
				private array &$exceptions
			) {}

			public function log($level, $message) : void
			{
				if ($level === \LogLevel::ERROR) {
					$this->errors[] = (string) $message;
				}
			}

			public function logException(\Throwable $e, $trace = null) : void
			{
				$this->exceptions[] = $e;
			}
		};

		$map = new SimpleCommandMap($logger);
		$map->register(new class extends Command {
			public function getBuilder() : CommandBuilder
			{
				return new CommandBuilder('explode', 'Throws an exception');
			}

			public function execute(CommandSender $sender, string $label, array $args) : bool
			{
				throw new \RuntimeException('command failure');
			}
		});

		$messages = [];
		$serverStub = $this->createStub(ProxyServer::class);
		$sender = new class($messages, $serverStub) implements CommandSender {
			/** @param list<string> $messages */
			public function __construct(
				private array &$messages,
				private ProxyServer $server
			) {}

			public function sendMessage(string $message) : void
			{
				$this->messages[] = $message;
			}

			public function getName() : string
			{
				return 'Tester';
			}

			public function getServer() : ProxyServer
			{
				return $this->server;
			}

			public function hasPermission(string $permission) : bool
			{
				return true;
			}
		};

		$result = $map->dispatch($sender, 'explode');

		self::assertFalse($result);
		self::assertCount(1, $loggedErrors);
		self::assertStringContainsString('command failure', $loggedErrors[0]);
		self::assertCount(1, $loggedExceptions);
		self::assertSame('command failure', $loggedExceptions[0]->getMessage());
		self::assertNotEmpty($messages);
	}
}
