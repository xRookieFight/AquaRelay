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

namespace aquarelay\config;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;
use function array_keys;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function is_dir;
use function mkdir;
use function rmdir;
use function scandir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;
use const DIRECTORY_SEPARATOR;

/**
 * Tests for ConfigUpdater migration, backups, map preservation, and ProxyConfig reload.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class ConfigUpdaterTest extends TestCase
{
	private string $tempDir;
	private string $resourcePath;

	protected function setUp() : void
	{
		$this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'aquarelay_cfg_test_' . uniqid('', true);
		mkdir($this->tempDir, 0o755, true);
		$this->resourcePath = __DIR__ . '/../../resources/';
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

	public function testMigrationPreservesUserValuesAddsMissingKeysAndBacksUpWithoutOverwriting() : void
	{
		$configFile = $this->tempDir . DIRECTORY_SEPARATOR . 'config.yml';
		$oldConfig = <<<YAML
game-settings:
  max-players: 120
  motd: "My Custom #1 Proxy"
  xbox-auth: false

server-settings:
  servers:
    custom-hub:
      address: 10.0.0.5
      port: 19135
      priority: 1
  selection-strategy: random

permissions:
  CustomAdmin:
    - "*"

misc-settings:
  debug-mode: true
  log-name: custom.log
  language: tur

network-settings:
  bind:
    address: 127.0.0.1
    port: 19140

config-version: 5
YAML;

		file_put_contents($configFile, $oldConfig);

		$updater = new ConfigUpdater();
		$backup1 = $updater->update($configFile, $this->resourcePath);

		self::assertSame($configFile . '.bak', $backup1);
		self::assertTrue(file_exists($backup1));
		self::assertSame($oldConfig, file_get_contents($backup1));

		$migratedRaw = file_get_contents($configFile);
		self::assertIsString($migratedRaw);
		self::assertStringContainsString('# Main configuration file for AquaRelay proxy', $migratedRaw);

		$migrated = Yaml::parse($migratedRaw);
		self::assertIsArray($migrated);

		// Config version bumped to 7.
		self::assertSame(ConfigUpdater::CONFIG_VERSION, $migrated['config-version']);

		// User values preserved.
		self::assertSame(120, $migrated['game-settings']['max-players']);
		self::assertSame('My Custom #1 Proxy', $migrated['game-settings']['motd']);
		self::assertFalse($migrated['game-settings']['xbox-auth']);
		self::assertSame('tur', $migrated['misc-settings']['language']);
		self::assertSame(19140, $migrated['network-settings']['bind']['port']);
		self::assertSame('random', $migrated['server-settings']['selection-strategy']);

		// Missing keys added from defaults.
		self::assertSame('www.aquarelay.dev', $migrated['game-settings']['sub-motd']);
		self::assertTrue($migrated['misc-settings']['command-injection']);
		self::assertTrue($migrated['misc-settings']['fast-transfer']);
		self::assertArrayHasKey('resource_pack-settings', $migrated);
		self::assertArrayHasKey('nethernet', $migrated['network-settings']);
		self::assertSame(256, $migrated['network-settings']['batch-threshold']);

		// User defined maps did not receive example entries.
		self::assertSame(['custom-hub'], array_keys($migrated['server-settings']['servers']));
		self::assertSame(['CustomAdmin' => ['*']], $migrated['permissions']);

		// A second migration creates config.yml.bak.1 and does not overwrite config.yml.bak.
		file_put_contents($configFile, "game-settings:\n  max-players: 77\nconfig-version: 6\n");
		$backup2 = $updater->update($configFile, $this->resourcePath);

		self::assertSame($configFile . '.bak.1', $backup2);
		self::assertSame($oldConfig, file_get_contents($backup1));
		self::assertStringContainsString('max-players: 77', (string) file_get_contents($backup2));
	}

	public function testProxyConfigLoadsMigratedDataImmediately() : void
	{
		$configFile = $this->tempDir . DIRECTORY_SEPARATOR . 'config.yml';
		// Old config missing resource_pack-settings, misc-settings.fast-transfer, network-settings.nethernet, etc.
		$oldConfig = <<<YAML
game-settings:
  max-players: 99
  motd: "Migrated MOTD"
  sub-motd: "Sub"
  xbox-auth: true

server-settings:
  servers:
    only-lobby:
      address: 127.0.0.1
      port: 19133
      priority: 1
  selection-strategy: priority

permissions: {}

misc-settings:
  debug-mode: false
  log-name: proxy.log
  language: eng

network-settings:
  bind:
    address: 0.0.0.0
    port: 19132

config-version: 4
YAML;

		file_put_contents($configFile, $oldConfig);

		$loaded = ProxyConfig::load($configFile, $this->resourcePath);

		self::assertSame(99, $loaded->getGameSettings()->getMaxPlayers());
		self::assertSame('Migrated MOTD', $loaded->getGameSettings()->getMotd());
		self::assertSame(['only-lobby'], array_keys($loaded->getServerSettings()->getServers()));
		self::assertTrue($loaded->getMiscSettings()->getFastTransfer());
		self::assertSame(1492, $loaded->getNetworkSettings()->getMaxMtu());
		self::assertFalse($loaded->getResourcePackSettings()->isEnabled());
	}

	public function testGenericMergeHandlesFutureUnknownKeysFromDefaultFile() : void
	{
		$defaultDir = $this->tempDir . DIRECTORY_SEPARATOR . 'defaults';
		mkdir($defaultDir, 0o755, true);

		file_put_contents($defaultDir . DIRECTORY_SEPARATOR . 'config.yml', <<<YAML
# Header
section:
  existing: default_val # inline comment
  brand-new-key: 42 # added by another developer
new-section:
  flag: true
server-settings:
  groups:
    example-group:
      - example-server
config-version: 7
YAML);

		$configFile = $this->tempDir . DIRECTORY_SEPARATOR . 'user.yml';
		file_put_contents($configFile, <<<YAML
section:
  existing: user_val
  user-extra: kept
server-settings:
  groups:
    my-group:
      - my-server
config-version: 6
YAML);

		$updater = new ConfigUpdater();
		$updater->update($configFile, $defaultDir);

		$parsed = Yaml::parseFile($configFile);
		self::assertSame('user_val', $parsed['section']['existing']);
		self::assertSame('kept', $parsed['section']['user-extra']);
		self::assertSame(42, $parsed['section']['brand-new-key']);
		self::assertTrue($parsed['new-section']['flag']);
		self::assertSame(['my-group' => ['my-server']], $parsed['server-settings']['groups']);
		self::assertSame(7, $parsed['config-version']);

		$raw = (string) file_get_contents($configFile);
		self::assertStringContainsString('# inline comment', $raw);
		self::assertStringContainsString('# added by another developer', $raw);
	}

	public function testMigrationFromVersion7PreservesValuesAndAddsVersion8Keys() : void
	{
		$configFile = $this->tempDir . DIRECTORY_SEPARATOR . 'config.yml';
		$v7Config = <<<YAML
game-settings:
  max-players: 42
  motd: "V7 Proxy"
  sub-motd: "sub.example"
  xbox-auth: false

server-settings:
  servers:
    hub:
      address: 10.1.2.3
      port: 19133
      priority: 1
      transport: raknet
  selection-strategy: least-players
  default-group: "main"
  fallback-group: "backup"
  groups:
    main:
      - hub

permissions:
  default-group: ""
  groups: {}
  players: {}

misc-settings:
  debug-mode: true
  log-name: v7.log
  language: tur
  command-injection: false
  fast-transfer: false

resource_pack-settings:
  enabled: false
  force-accept: false
  overwrite-client-packs: false

network-settings:
  bind:
    address: 127.0.0.1
    port: 29132
  batch-threshold: 512
  compression-level: 4
  max-mtu: 1400
  encryption: false
  login-timeout: 15
  max-connections-per-address: 5
  max-packets-per-second: 250
  forwarding-secret: "my-secret"
  nethernet:
    enabled: false

config-version: 7
YAML;

		file_put_contents($configFile, $v7Config);

		$loaded = ProxyConfig::load($configFile, $this->resourcePath);

		$migrated = Yaml::parseFile($configFile);
		self::assertSame(8, $migrated['config-version']);
		self::assertSame(42, $loaded->getGameSettings()->getMaxPlayers());
		self::assertSame('V7 Proxy', $loaded->getGameSettings()->getMotd());
		self::assertSame('least-players', $loaded->getServerSettings()->getSelectionStrategy());
		self::assertSame('main', $loaded->getServerSettings()->getDefaultGroup());
		self::assertSame('backup', $loaded->getServerSettings()->getFallbackGroup());
		self::assertSame(['hub'], array_keys($loaded->getServerSettings()->getServers()));
		self::assertFalse($loaded->getMiscSettings()->getFastTransfer());
		self::assertSame('my-secret', $loaded->getNetworkSettings()->getForwardingSecret());
		self::assertSame(10, $loaded->getNetworkSettings()->getBackendConnectTimeout());
		self::assertSame(2, $loaded->getNetworkSettings()->getBackendConnectAttempts());
		self::assertSame([], $loaded->getServerSettings()->getForcedHosts());
	}
}
