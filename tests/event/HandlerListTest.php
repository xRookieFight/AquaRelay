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

namespace aquarelay\event;

use PHPUnit\Framework\TestCase;

/**
 * Tests for HandlerList event dispatch and error isolation.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class HandlerListTest extends TestCase
{
	protected function setUp() : void
	{
		HandlerList::unregisterAll();
		HandlerList::setLogger(null);
	}

	protected function tearDown() : void
	{
		HandlerList::unregisterAll();
		HandlerList::setLogger(null);
	}

	public function testExceptionInListenerIsLoggedAndDoesNotStopOtherListeners() : void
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

		HandlerList::setLogger($logger);

		$secondCalled = false;
		$throwingListener = new class implements Listener {
			public function onTest(HandlerListTestEvent $event) : void
			{
				throw new \RuntimeException('boom');
			}
		};
		$secondListener = new class($secondCalled) implements Listener {
			public function __construct(private bool &$called) {}

			public function onTest(HandlerListTestEvent $event) : void
			{
				$this->called = true;
			}
		};

		HandlerList::register($throwingListener);
		HandlerList::register($secondListener);

		$event = new HandlerListTestEvent();
		HandlerList::callEvent($event);

		self::assertTrue($secondCalled);
		self::assertCount(1, $loggedErrors);
		self::assertStringContainsString('boom', $loggedErrors[0]);
		self::assertCount(1, $loggedExceptions);
		self::assertSame('boom', $loggedExceptions[0]->getMessage());
	}
}

/**
 * @internal
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class HandlerListTestEvent extends Event
{
}
