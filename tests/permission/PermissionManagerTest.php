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

namespace aquarelay\permission;

use aquarelay\config\category\GameSettings;
use aquarelay\config\category\MiscSettings;
use aquarelay\config\category\NetherNetSettings;
use aquarelay\config\category\NetworkSettings;
use aquarelay\config\category\PermissionSettings;
use aquarelay\config\category\ResourcePackSettings;
use aquarelay\config\category\ServerSettings;
use aquarelay\config\ProxyConfig;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests for PermissionManager groups, inheritance, negation, XUIDs, and attachments.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class PermissionManagerTest extends TestCase
{
	/**
	 * @param array<mixed> $permissionsData
	 */
	private function makeManager(array $permissionsData) : PermissionManager
	{
		$config = new ProxyConfig(
			new GameSettings(50, 'motd', 'sub', true),
			new ServerSettings([], 'priority'),
			PermissionSettings::fromArray($permissionsData),
			new MiscSettings(false, 'proxy.log', 'eng', true, true),
			new NetworkSettings('0.0.0.0', 19132, 256, 6, 1492, NetherNetSettings::fromArray([])),
			new ResourcePackSettings(false, false, false)
		);

		return new PermissionManager($config);
	}

	public function testDefaultConfigGrantsNoPermissionsToAnyone() : void
	{
		$parsed = Yaml::parseFile(__DIR__ . '/../../resources/config.yml');
		$manager = $this->makeManager((array) ($parsed['permissions'] ?? []));

		self::assertFalse($manager->hasPermission('xRookieFight', DefaultPermissionNames::COMMAND_PROXYLIST));
		self::assertFalse($manager->hasPermission('GabBiswajit', DefaultPermissionNames::COMMAND_PROXYSTOP));
		self::assertFalse($manager->hasPermission('Anyone', DefaultPermissionNames::COMMAND_TRANSFER_SELF));
	}

	public function testLegacyPermissionsFormatStillWorks() : void
	{
		$manager = $this->makeManager([
			'Steve' => [
				'aquarelay.command.proxylist',
				'aquarelay.command.transfer.*',
			],
		]);

		self::assertTrue($manager->hasPermission('Steve', 'aquarelay.command.proxylist'));
		self::assertTrue($manager->hasPermission('steve', 'aquarelay.command.transfer.self'));
		self::assertTrue($manager->hasPermission('Steve', 'aquarelay.command.transfer.other'));
		self::assertFalse($manager->hasPermission('Steve', 'aquarelay.command.proxystop'));
	}

	public function testNegativePermissionsAndSpecificityRules() : void
	{
		$manager = $this->makeManager([
			'players' => [
				'Alice' => [
					'*',
					'-aquarelay.command.proxystop',
				],
				'Bob' => [
					'-aquarelay.command.*',
					'aquarelay.command.proxylist',
				],
				'Charlie' => [
					'aquarelay.command.proxylist',
					'-aquarelay.command.proxylist',
				],
				'Dana' => [
					'aquarelay.*',
					'-aquarelay.command.*',
				],
			],
		]);

		// More specific negative beats wildcard positive.
		self::assertTrue($manager->hasPermission('Alice', 'aquarelay.command.proxylist'));
		self::assertFalse($manager->hasPermission('Alice', 'aquarelay.command.proxystop'));

		// More specific positive beats wildcard negative.
		self::assertTrue($manager->hasPermission('Bob', 'aquarelay.command.proxylist'));
		self::assertFalse($manager->hasPermission('Bob', 'aquarelay.command.proxystop'));

		// Same specificity at same level: negative wins over positive.
		self::assertFalse($manager->hasPermission('Charlie', 'aquarelay.command.proxylist'));

		// Deeper wildcard beats shallower wildcard.
		self::assertTrue($manager->hasPermission('Dana', 'aquarelay.other.node'));
		self::assertFalse($manager->hasPermission('Dana', 'aquarelay.command.proxylist'));
	}

	public function testGroupsInheritanceDefaultGroupAndCycles() : void
	{
		$manager = $this->makeManager([
			'default-group' => 'guest',
			'groups' => [
				'guest' => [
					'permissions' => [
						'aquarelay.command.proxylist',
						'-aquarelay.command.proxystop',
					],
				],
				'mod' => [
					'inherit' => ['guest'],
					'permissions' => [
						'aquarelay.command.transfer.*',
						'-aquarelay.command.transfer.other',
					],
				],
				'admin' => [
					'inherit' => ['mod'],
					'permissions' => [
						'*',
					],
				],
				'cycA' => [
					'inherit' => ['cycB'],
					'permissions' => ['foo.a'],
				],
				'cycB' => [
					'inherit' => ['cycA'],
					'permissions' => ['foo.b'],
				],
			],
			'players' => [
				'ModUser' => [
					'groups' => ['mod'],
				],
				'AdminUser' => [
					'groups' => ['admin'],
				],
				'CycleUser' => [
					'groups' => ['cycA'],
				],
			],
		]);

		// Unknown player inherits default group.
		self::assertTrue($manager->hasPermission('NewPlayer', 'aquarelay.command.proxylist'));
		self::assertFalse($manager->hasPermission('NewPlayer', 'aquarelay.command.transfer.self'));

		// Mod inherits guest and adds transfer.self while denying transfer.other.
		self::assertTrue($manager->hasPermission('ModUser', 'aquarelay.command.proxylist'));
		self::assertTrue($manager->hasPermission('ModUser', 'aquarelay.command.transfer.self'));
		self::assertFalse($manager->hasPermission('ModUser', 'aquarelay.command.transfer.other'));

		// Admin inherits mod -> guest, and admin's '*' overrides parent denials.
		self::assertTrue($manager->hasPermission('AdminUser', 'aquarelay.command.transfer.other'));
		self::assertTrue($manager->hasPermission('AdminUser', 'aquarelay.command.proxystop'));

		// Cyclic inheritance resolves cleanly without hanging.
		self::assertTrue($manager->hasPermission('CycleUser', 'foo.a'));
		self::assertTrue($manager->hasPermission('CycleUser', 'foo.b'));
		self::assertFalse($manager->hasPermission('CycleUser', 'foo.c'));
	}

	public function testXuidEntriesAndPrecedenceOverName() : void
	{
		$manager = $this->makeManager([
			'groups' => [
				'vip' => ['permissions' => ['aquarelay.vip']],
			],
			'players' => [
				'2535412345678901' => [
					'groups' => ['vip'],
					'permissions' => ['aquarelay.command.proxystop'],
				],
				'RenamedPlayer' => [
					'-aquarelay.command.proxystop',
					'aquarelay.name.only',
				],
			],
		]);

		self::assertFalse($manager->hasPermission('SomeOtherName', 'aquarelay.command.proxystop'));
		self::assertTrue($manager->hasPermission('SomeOtherName', 'aquarelay.command.proxystop', '2535412345678901'));
		self::assertTrue($manager->hasPermission('SomeOtherName', 'aquarelay.vip', '2535412345678901'));

		// XUID direct entry overrides name direct entry, while non-matching falls through to name entry.
		self::assertTrue($manager->hasPermission('RenamedPlayer', 'aquarelay.command.proxystop', '2535412345678901'));
		self::assertTrue($manager->hasPermission('RenamedPlayer', 'aquarelay.name.only', '2535412345678901'));
	}

	public function testAttachmentsDenyWithFalseAndRemoveAttachment() : void
	{
		$manager = $this->makeManager([
			'players' => [
				'Admin' => ['*'],
			],
		]);

		self::assertTrue($manager->hasPermission('Admin', 'aquarelay.command.proxystop'));

		$denyAttachment = new PermissionAttachment();
		$denyAttachment->setPermission('aquarelay.command.proxystop', false);
		$manager->addAttachment('Admin', $denyAttachment);

		self::assertFalse($manager->hasPermission('Admin', 'aquarelay.command.proxystop'));
		self::assertTrue($manager->hasPermission('Admin', 'aquarelay.command.proxylist'));

		self::assertTrue($manager->removeAttachment('Admin', $denyAttachment));
		self::assertFalse($manager->removeAttachment('Admin', $denyAttachment));
		self::assertTrue($manager->hasPermission('Admin', 'aquarelay.command.proxystop'));
	}
}
