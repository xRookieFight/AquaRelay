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

namespace aquarelay\plugin {

	use aquarelay\plugin\loader\DescribablePluginLoaderInterface;
	use aquarelay\ProxyServer;
	use aquarelay\utils\MainLogger;
	use PHPUnit\Framework\TestCase;
	use function basename;
	use function file_put_contents;
	use function implode;
	use function is_dir;
	use function mkdir;
	use function rmdir;
	use function scandir;
	use function str_ends_with;
	use function sys_get_temp_dir;
	use function uniqid;
	use function unlink;
	use const DIRECTORY_SEPARATOR;

	/**
	 * Tests for PluginLoader compatibility and PluginManager lifecycle ordering.
	 *
	 * @author xRookieFight
	 * @since 1.0.2
	 */
	final class PluginLoaderAndManagerTest extends TestCase
	{
		private string $tempDir;

		protected function setUp() : void
		{
			$this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'aquarelay_plugin_test_' . uniqid('', true);
			mkdir($this->tempDir, 0o755, true);
		}

		protected function tearDown() : void
		{
			$this->removeDir($this->tempDir);
		}

		private function removeDir(string $dir) : void
		{
			if (!is_dir($dir)) {
				return;
			}
			foreach (scandir($dir) ?: [] as $entry) {
				if ($entry === '.' || $entry === '..') {
					continue;
				}
				$path = $dir . DIRECTORY_SEPARATOR . $entry;
				if (is_dir($path)) {
					$this->removeDir($path);
				} else {
					@unlink($path);
				}
			}
			@rmdir($dir);
		}

		private function createServerStub(PluginTestLogger $logger) : ProxyServer
		{
			$server = $this->createStub(ProxyServer::class);
			$server->method('getLogger')->willReturn($logger);
			return $server;
		}

		public function testIsCompatibleSemverComparison() : void
		{
			$logger = new PluginTestLogger();
			$loader = new PluginLoader($this->createServerStub($logger), $this->tempDir);

			self::assertTrue($loader->isCompatible('1.1.5', '1.2.0'));
			self::assertFalse($loader->isCompatible('1.2.0', '1.1.5'));
			self::assertTrue($loader->isCompatible('1.1.5', '1.1.5'));
			self::assertTrue($loader->isCompatible('1.1.5', '1.1.6'));
			self::assertFalse($loader->isCompatible('1.1.5', '1.1.4'));
			self::assertFalse($loader->isCompatible('1.0.0', '2.0.0'));
			self::assertFalse($loader->isCompatible('2.0.0', '1.0.0'));
			self::assertTrue($loader->isCompatible('1.1', '1.2.0'));
		}

		public function testLoadAndEnableInDependencyOrderAndSoftDependOrder() : void
		{
			$logger = new PluginTestLogger();
			$server = $this->createServerStub($logger);
			$pluginLoader = new PluginLoader($server, $this->tempDir);

			$events = [];

			file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . '01_app.stub', 'app');
			file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . '02_mid.stub', 'mid');
			file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . '03_core.stub', 'core');
			file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . '04_missing.stub', 'missing');
			file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . '05_cycA.stub', 'cycA');
			file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . '06_cycB.stub', 'cycB');

			$descriptions = [
				'01_app.stub' => PluginDescription::fromYaml([
					'name' => 'App',
					'version' => '1.0.0',
					'aquarelay' => '1.0.0',
					'main' => \TestPlugins\RecordingPlugin::class,
					'depend' => ['Core'],
					'softdepend' => ['Mid'],
				]),
				'02_mid.stub' => PluginDescription::fromYaml([
					'name' => 'Mid',
					'version' => '1.0.0',
					'aquarelay' => '1.0.0',
					'main' => \TestPlugins\RecordingPlugin::class,
					'depend' => ['Core'],
				]),
				'03_core.stub' => PluginDescription::fromYaml([
					'name' => 'Core',
					'version' => '1.0.0',
					'aquarelay' => '1.0.0',
					'main' => \TestPlugins\RecordingPlugin::class,
				]),
				'04_missing.stub' => PluginDescription::fromYaml([
					'name' => 'NeedsGhost',
					'version' => '1.0.0',
					'aquarelay' => '1.0.0',
					'main' => \TestPlugins\RecordingPlugin::class,
					'depend' => ['Ghost'],
				]),
				'05_cycA.stub' => PluginDescription::fromYaml([
					'name' => 'CycA',
					'version' => '1.0.0',
					'aquarelay' => '1.0.0',
					'main' => \TestPlugins\RecordingPlugin::class,
					'depend' => ['CycB'],
				]),
				'06_cycB.stub' => PluginDescription::fromYaml([
					'name' => 'CycB',
					'version' => '1.0.0',
					'aquarelay' => '1.0.0',
					'main' => \TestPlugins\RecordingPlugin::class,
					'depend' => ['CycA'],
				]),
			];

			\TestPlugins\RecordingPlugin::$events = [];

			$stubLoader = new class($server, $descriptions) implements DescribablePluginLoaderInterface {
				/** @param array<string, PluginDescription> $descriptions */
				public function __construct(
					private ProxyServer $server,
					private array $descriptions
				) {}

				public function canLoad(string $path) : bool
				{
					return str_ends_with($path, '.stub');
				}

				public function getDescription(string $path) : PluginDescription
				{
					return $this->descriptions[basename($path)];
				}

				public function load(string $path) : Plugin
				{
					$desc = $this->getDescription($path);
					$plugin = new \TestPlugins\RecordingPlugin();
					$plugin->setDescription($desc);
					$plugin->setServer($this->server);
					$plugin->onLoad();
					return $plugin;
				}
			};

			$pluginLoader->registerLoader($stubLoader);
			$manager = new PluginManager($server, $pluginLoader);
			$manager->loadPlugins();

			self::assertSame([
				'load:Core',
				'load:Mid',
				'load:App',
				'enable:Core',
				'enable:Mid',
				'enable:App',
			], \TestPlugins\RecordingPlugin::$events);

			self::assertTrue($manager->getPlugin('Core')?->isEnabled());
			self::assertTrue($manager->getPlugin('Mid')?->isEnabled());
			self::assertTrue($manager->getPlugin('App')?->isEnabled());
			self::assertNull($manager->getPlugin('NeedsGhost'));
			self::assertNull($manager->getPlugin('CycA'));
			self::assertNull($manager->getPlugin('CycB'));

			$allErrors = implode("\n", PluginTestLogger::$errors);
			self::assertStringContainsString('Ghost', $allErrors);
			self::assertStringContainsString('Circular dependency', $allErrors);
		}

		public function testPluginRemainsDisabledIfOnEnableThrows() : void
		{
			$logger = new PluginTestLogger();
			$server = $this->createServerStub($logger);
			$pluginLoader = new PluginLoader($server, $this->tempDir);

			file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . '01_broken.stub', 'broken');
			file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . '02_dependent.stub', 'dependent');

			$descriptions = [
				'01_broken.stub' => PluginDescription::fromYaml([
					'name' => 'Broken',
					'version' => '1.0.0',
					'aquarelay' => '1.0.0',
					'main' => \TestPlugins\ThrowingEnablePlugin::class,
				]),
				'02_dependent.stub' => PluginDescription::fromYaml([
					'name' => 'Dependent',
					'version' => '1.0.0',
					'aquarelay' => '1.0.0',
					'main' => \TestPlugins\RecordingPlugin::class,
					'depend' => ['Broken'],
				]),
			];

			$stubLoader = new class($server, $descriptions) implements DescribablePluginLoaderInterface {
				/** @param array<string, PluginDescription> $descriptions */
				public function __construct(
					private ProxyServer $server,
					private array $descriptions
				) {}

				public function canLoad(string $path) : bool
				{
					return str_ends_with($path, '.stub');
				}

				public function getDescription(string $path) : PluginDescription
				{
					return $this->descriptions[basename($path)];
				}

				public function load(string $path) : Plugin
				{
					$desc = $this->getDescription($path);
					$class = $desc->getMain();
					/** @var Plugin $plugin */
					$plugin = new $class();
					$plugin->setDescription($desc);
					$plugin->setServer($this->server);
					$plugin->onLoad();
					return $plugin;
				}
			};

			$pluginLoader->registerLoader($stubLoader);
			$manager = new PluginManager($server, $pluginLoader);
			$manager->loadPlugins();

			$broken = $manager->getPlugin('Broken');
			$dependent = $manager->getPlugin('Dependent');

			self::assertNotNull($broken);
			self::assertFalse($broken->isEnabled());
			self::assertNotNull($dependent);
			self::assertFalse($dependent->isEnabled());

			$allErrors = implode("\n", PluginTestLogger::$errors);
			self::assertStringContainsString('onEnable exploded', $allErrors);
			self::assertStringContainsString('Dependency Broken is not enabled', $allErrors);
		}
	}

	/**
	 * @internal
	 *
	 * @author xRookieFight
	 * @since 1.0.2
	 */
	final class PluginTestLogger extends MainLogger
	{
		/** @var list<string> */
		public static array $errors = [];
		/** @var list<string> */
		public static array $infos = [];

		public function __construct()
		{
			self::$errors = [];
			self::$infos = [];
		}

		public function error($message) : void
		{
			self::$errors[] = (string) $message;
		}

		public function info($message) : void
		{
			self::$infos[] = (string) $message;
		}

		public function warning($message) : void
		{
		}

		public function logException(\Throwable $e, $trace = null) : void
		{
		}
	}
}

namespace TestPlugins {

	use aquarelay\plugin\Plugin;

	/**
	 * @internal
	 *
	 * @author xRookieFight
	 * @since 1.0.2
	 */
	final class RecordingPlugin extends Plugin
	{
		/** @var list<string> */
		public static array $events = [];

		public function onLoad() : void
		{
			self::$events[] = 'load:' . $this->getName();
		}

		public function onEnable() : void
		{
			self::$events[] = 'enable:' . $this->getName();
		}
	}

	/**
	 * @internal
	 *
	 * @author xRookieFight
	 * @since 1.0.2
	 */
	final class ThrowingEnablePlugin extends Plugin
	{
		public function onEnable() : void
		{
			throw new \RuntimeException('onEnable exploded');
		}
	}
}
