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

namespace aquarelay\player;

use aquarelay\form\Form;
use aquarelay\ProxyServer;
use aquarelay\utils\MainLogger;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Tests for Player::onFormSubmit error isolation.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class PlayerFormSubmitTest extends TestCase
{
	public function testExceptionInFormCallbackIsLoggedAndFormRemoved() : void
	{
		$logger = new CapturingMainLogger();

		$server = $this->createStub(ProxyServer::class);
		$server->method('getLogger')->willReturn($logger);

		$reflection = new ReflectionClass(Player::class);
		$player = $reflection->newInstanceWithoutConstructor();

		$serverProp = $reflection->getProperty('proxyServer');
		$serverProp->setValue($player, $server);

		$form = new class implements Form {
			public function handleResponse(Player $player, mixed $data) : void
			{
				throw new \RuntimeException('form exploded');
			}

			public function jsonSerialize() : mixed
			{
				return [];
			}
		};

		$formsProp = $reflection->getProperty('forms');
		$formsProp->setValue($player, [7 => $form]);

		self::assertTrue($player->hasPendingForm(7));
		self::assertTrue($player->onFormSubmit(7, null));
		self::assertFalse($player->hasPendingForm(7));
		self::assertCount(1, CapturingMainLogger::$errors);
		self::assertStringContainsString('form exploded', CapturingMainLogger::$errors[0]);
		self::assertCount(1, CapturingMainLogger::$exceptions);
		self::assertSame('form exploded', CapturingMainLogger::$exceptions[0]->getMessage());
	}
}

/**
 * @internal
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class CapturingMainLogger extends MainLogger
{
	/** @var list<string> */
	public static array $errors = [];
	/** @var list<\Throwable> */
	public static array $exceptions = [];

	public function __construct()
	{
		self::$errors = [];
		self::$exceptions = [];
	}

	public function error($message) : void
	{
		self::$errors[] = (string) $message;
	}

	public function logException(\Throwable $e, $trace = null) : void
	{
		self::$exceptions[] = $e;
	}
}
