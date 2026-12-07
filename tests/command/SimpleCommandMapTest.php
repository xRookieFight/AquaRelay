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
use aquarelay\ProxyServer;
use PHPUnit\Framework\TestCase;

/**
 * Tests for SimpleCommandMap dispatch and error isolation.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class SimpleCommandMapTest extends TestCase
{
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
