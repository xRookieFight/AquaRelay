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

namespace aquarelay\plugin;

use aquarelay\command\builder\CommandBuilder;
use aquarelay\command\Command;
use aquarelay\command\sender\CommandSender;
use aquarelay\command\SimpleCommandMap;
use aquarelay\event\Event;
use aquarelay\event\HandlerList;
use aquarelay\event\Listener;
use aquarelay\ProxyServer;
use aquarelay\task\TaskScheduler;
use aquarelay\utils\MainLogger;
use PHPUnit\Framework\TestCase;

/**
 * Tests that disabling a plugin removes its listeners, commands, and scheduled tasks.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class PluginDisableCleanupTest extends TestCase
{
	protected function setUp() : void
	{
		HandlerList::unregisterAll();
	}

	protected function tearDown() : void
	{
		HandlerList::unregisterAll();
	}

	public function testDisablePluginCleansUpListenersCommandsAndTasks() : void
	{
		$logger = new CleanupTestLogger();
		$commandMap = new SimpleCommandMap($logger);
		$scheduler = new TaskScheduler();

		$server = $this->createStub(ProxyServer::class);
		$server->method('getLogger')->willReturn($logger);
		$server->method('getCommandMap')->willReturn($commandMap);
		$server->method('getScheduler')->willReturn($scheduler);

		$pluginA = new class extends Plugin {};
		$pluginA->setDescription(new PluginDescription('PluginA', '1.0.0', '1.0.0', 'Dummy\\PluginA'));
		$pluginA->setServer($server);
		$pluginA->setEnabled(true);

		$pluginB = new class extends Plugin {};
		$pluginB->setDescription(new PluginDescription('PluginB', '1.0.0', '1.0.0', 'Dummy\\PluginB'));
		$pluginB->setServer($server);
		$pluginB->setEnabled(true);

		self::assertInstanceOf(TaskScheduler::class, $pluginA->getScheduler());

		$eventsSeen = [];
		$pluginA->registerEvent(new class($eventsSeen) implements Listener {
			/** @param list<string> $eventsSeen */
			public function __construct(private array &$eventsSeen) {}
			public function onDummy(CleanupDummyEvent $event) : void { $this->eventsSeen[] = 'A'; }
		});
		$pluginB->registerEvent(new class($eventsSeen) implements Listener {
			/** @param list<string> $eventsSeen */
			public function __construct(private array &$eventsSeen) {}
			public function onDummy(CleanupDummyEvent $event) : void { $this->eventsSeen[] = 'B'; }
		});

		$pluginA->registerCommand(new class extends Command {
			public function getBuilder() : CommandBuilder
			{
				return new CommandBuilder('alpha', 'Alpha cmd', '', ['a']);
			}

			public function execute(CommandSender $sender, string $label, array $args) : bool
			{
				return true;
			}
		});
		$pluginB->registerCommand(new class extends Command {
			public function getBuilder() : CommandBuilder
			{
				return new CommandBuilder('beta', 'Beta cmd', '', ['b']);
			}

			public function execute(CommandSender $sender, string $label, array $args) : bool
			{
				return true;
			}
		});

		$taskA = $pluginA->getScheduler()->scheduleRepeating(static function () : void {}, 10);
		$taskB = $pluginB->getScheduler()->scheduleRepeating(static function () : void {}, 10);

		self::assertTrue($scheduler->isTaskScheduled($taskA));
		self::assertTrue($scheduler->isTaskScheduled($taskB));
		self::assertNotNull($commandMap->getCommand('alpha'));
		self::assertNotNull($commandMap->getCommand('a'));
		self::assertNotNull($commandMap->getCommand('beta'));

		$loader = $this->createStub(PluginLoader::class);
		$manager = new PluginManager($server, $loader);
		$manager->disablePlugin($pluginA);

		self::assertFalse($pluginA->isEnabled());
		self::assertFalse($scheduler->isTaskScheduled($taskA));
		self::assertTrue($scheduler->isTaskScheduled($taskB));
		self::assertNull($commandMap->getCommand('alpha'));
		self::assertNull($commandMap->getCommand('a'));
		self::assertNotNull($commandMap->getCommand('beta'));
		self::assertNotNull($commandMap->getCommand('b'));

		HandlerList::callEvent(new CleanupDummyEvent());
		self::assertSame(['B'], $eventsSeen);
	}
}

/**
 * @internal
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class CleanupDummyEvent extends Event
{
}

/**
 * @internal
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class CleanupTestLogger extends MainLogger
{
	public function __construct() {}
	public function info($message) : void {}
	public function error($message) : void {}
	public function logException(\Throwable $e, $trace = null) : void {}
}
