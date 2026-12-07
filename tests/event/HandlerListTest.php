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

use aquarelay\plugin\Plugin;
use PHPUnit\Framework\TestCase;

/**
 * Tests for HandlerList dispatch, priorities, cancellation, ownership, and error isolation.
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

	public function testPriorityOrderAndDefaultUnannotatedListeners() : void
	{
		$order = [];
		$listener = new class($order) implements Listener {
			/** @param list<string> $order */
			public function __construct(private array &$order) {}

			#[EventHandler(priority: EventPriority::MONITOR)]
			public function onMonitor(HandlerListTestEvent $event) : void
			{
				$this->order[] = 'MONITOR';
			}

			public function onDefaultNormal(HandlerListTestEvent $event) : void
			{
				$this->order[] = 'NORMAL_DEFAULT';
			}

			#[EventHandler(priority: EventPriority::HIGHEST)]
			public function onHighest(HandlerListTestEvent $event) : void
			{
				$this->order[] = 'HIGHEST';
			}

			#[EventHandler(priority: EventPriority::LOW)]
			public function onLow(HandlerListTestEvent $event) : void
			{
				$this->order[] = 'LOW';
			}

			#[EventHandler(priority: EventPriority::LOWEST)]
			public function onLowest(HandlerListTestEvent $event) : void
			{
				$this->order[] = 'LOWEST';
			}

			#[EventHandler(priority: EventPriority::HIGH)]
			public function onHigh(HandlerListTestEvent $event) : void
			{
				$this->order[] = 'HIGH';
			}
		};

		HandlerList::register($listener);
		HandlerList::callEvent(new HandlerListTestEvent());

		self::assertSame(['LOWEST', 'LOW', 'NORMAL_DEFAULT', 'HIGH', 'HIGHEST', 'MONITOR'], $order);
	}

	public function testHandleCancelledReceivesCancelledEvents() : void
	{
		$seen = [];
		$listener = new class($seen) implements Listener {
			/** @param list<string> $seen */
			public function __construct(private array &$seen) {}

			#[EventHandler(priority: EventPriority::LOW)]
			public function cancelIt(HandlerListCancellableEvent $event) : void
			{
				$this->seen[] = 'LOW';
				$event->setCancelled(true);
			}

			public function skippedNormal(HandlerListCancellableEvent $event) : void
			{
				$this->seen[] = 'NORMAL_SKIPPED';
			}

			#[EventHandler(priority: EventPriority::MONITOR, handleCancelled: true)]
			public function monitorCancelled(HandlerListCancellableEvent $event) : void
			{
				$this->seen[] = 'MONITOR:' . ($event->isCancelled() ? 'cancelled' : 'active');
			}

			/**
			 * @priority HIGH
			 * @handleCancelled
			 */
			public function docblockHandleCancelled(HandlerListCancellableEvent $event) : void
			{
				$this->seen[] = 'HIGH_DOCBLOCK';
			}
		};

		HandlerList::register($listener);
		$event = new HandlerListCancellableEvent();
		HandlerList::callEvent($event);

		self::assertSame(['LOW', 'HIGH_DOCBLOCK', 'MONITOR:cancelled'], $seen);
	}

	public function testHasHandlersAndUnregisterPerListenerAndPerPlugin() : void
	{
		self::assertFalse(HandlerList::hasHandlers(HandlerListTestEvent::class));

		$pluginA = new class extends Plugin {};
		$pluginB = new class extends Plugin {};

		$calls = [];
		$listenerA1 = new class($calls) implements Listener {
			/** @param list<string> $calls */
			public function __construct(private array &$calls) {}
			public function onEvent(HandlerListTestEvent $event) : void { $this->calls[] = 'A1'; }
		};
		$listenerA2 = new class($calls) implements Listener {
			/** @param list<string> $calls */
			public function __construct(private array &$calls) {}
			public function onEvent(HandlerListTestEvent $event) : void { $this->calls[] = 'A2'; }
		};
		$listenerB = new class($calls) implements Listener {
			/** @param list<string> $calls */
			public function __construct(private array &$calls) {}
			public function onEvent(HandlerListTestEvent $event) : void { $this->calls[] = 'B'; }
		};

		HandlerList::register($listenerA1, $pluginA);
		HandlerList::register($listenerA2, $pluginA);
		HandlerList::register($listenerB, $pluginB);

		self::assertTrue(HandlerList::hasHandlers(HandlerListTestEvent::class));

		HandlerList::unregister($listenerA1);
		HandlerList::callEvent(new HandlerListTestEvent());
		self::assertSame(['A2', 'B'], $calls);

		$calls = [];
		HandlerList::unregisterPlugin($pluginA);
		HandlerList::callEvent(new HandlerListTestEvent());
		self::assertSame(['B'], $calls);
		self::assertTrue(HandlerList::hasHandlers(HandlerListTestEvent::class));

		HandlerList::unregisterPlugin($pluginB);
		self::assertFalse(HandlerList::hasHandlers(HandlerListTestEvent::class));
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

/**
 * @internal
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class HandlerListCancellableEvent extends Event implements Cancellable
{
	use CancellableTrait;
}
