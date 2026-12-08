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

namespace aquarelay\server;

use aquarelay\config\category\ServerSettings;
use PHPUnit\Framework\TestCase;
use function array_map;

/**
 * Tests for ServerManager registration, groups, strategies, and fallback selection.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class ServerManagerTest extends TestCase
{
	public function testRegisterUnregisterAndGetByAddress() : void
	{
		$settings = new ServerSettings([
			'lobby-1' => ['address' => 'Lobby.Local', 'port' => 19133, 'priority' => 1],
		], 'priority');

		$manager = new ServerManager($settings);

		self::assertSame('lobby-1', $manager->getByAddress('lobby.local', 19133)?->getName());
		self::assertNull($manager->getByAddress('lobby.local', 19134));
		self::assertNull($manager->getByAddress('other.local', 19133));

		$dynamic = BackendServer::create('game-1', '10.0.0.10', 19140, 2);
		self::assertTrue($manager->register($dynamic, ['games']));
		self::assertFalse($manager->register($dynamic));

		self::assertSame($dynamic, $manager->get('game-1'));
		self::assertSame($dynamic, $manager->getByAddress('10.0.0.10', 19140));
		self::assertSame([$dynamic], $manager->getGroup('games'));

		self::assertTrue($manager->unregister('game-1'));
		self::assertFalse($manager->unregister('game-1'));
		self::assertNull($manager->get('game-1'));
		self::assertSame([], $manager->getGroup('games'));
	}

	public function testGroupsAndDefaultGroupSelection() : void
	{
		$settings = new ServerSettings(
			[
				'lobby-1' => ['address' => '127.0.0.1', 'port' => 19133, 'priority' => 2],
				'lobby-2' => ['address' => '127.0.0.1', 'port' => 19134, 'priority' => 1],
				'surv-1' => ['address' => '127.0.0.1', 'port' => 19135, 'priority' => 1],
			],
			'priority',
			[
				'lobby' => ['lobby-1', 'lobby-2'],
				'survival' => ['strategy' => 'round-robin', 'servers' => ['surv-1']],
			],
			'lobby',
			null
		);

		$manager = new ServerManager($settings);

		$groups = $manager->getGroups();
		self::assertSame(['lobby-1', 'lobby-2'], array_map(static fn(BackendServer $s) : string => $s->getName(), $groups['lobby']));
		self::assertSame(['surv-1'], array_map(static fn(BackendServer $s) : string => $s->getName(), $groups['survival']));
		self::assertSame([], $manager->getGroup('unknown'));

		// Default group is lobby; lobby-2 has lower priority number (higher priority).
		self::assertSame('lobby-2', $manager->select()->getName());
		self::assertSame('lobby-1', $manager->select(['lobby-2'])->getName());
		self::assertSame('surv-1', $manager->select([], 'survival')->getName());

		$this->expectException(ServerException::class);
		$manager->select(['lobby-1', 'lobby-2']);
	}

	public function testStrategiesRoundRobinRandomLeastPlayersAndWeighted() : void
	{
		// Round robin
		$rr = new ServerManager(new ServerSettings([
			'a' => ['address' => '127.0.0.1', 'port' => 19133, 'priority' => 1],
			'b' => ['address' => '127.0.0.1', 'port' => 19134, 'priority' => 2],
		], 'round-robin'));

		self::assertSame('a', $rr->select()->getName());
		self::assertSame('b', $rr->select()->getName());
		self::assertSame('a', $rr->select()->getName());

		// Random
		$rand = new ServerManager(new ServerSettings([
			'a' => ['address' => '127.0.0.1', 'port' => 19133, 'priority' => 1],
			'b' => ['address' => '127.0.0.1', 'port' => 19134, 'priority' => 2],
		], 'random'));
		self::assertContains($rand->select()->getName(), ['a', 'b']);

		// Least players
		$lp = new ServerManager(new ServerSettings([
			'busy' => ['address' => '127.0.0.1', 'port' => 19133, 'priority' => 1],
			'quiet' => ['address' => '127.0.0.1', 'port' => 19134, 'priority' => 5],
			'tied-better-prio' => ['address' => '127.0.0.1', 'port' => 19135, 'priority' => 2],
		], 'least-players'));
		$counts = ['busy' => 10, 'quiet' => 3, 'tied-better-prio' => 3];
		$lp->setPlayerCountProvider(static fn(BackendServer $s) : int => $counts[$s->getName()] ?? 0);

		self::assertSame('tied-better-prio', $lp->select()->getName());
		self::assertSame('quiet', $lp->select(['tied-better-prio'])->getName());

		// Weighted: zero weight server is skipped when positive weight servers exist.
		$weighted = new ServerManager(new ServerSettings([
			'drained' => ['address' => '127.0.0.1', 'port' => 19133, 'priority' => 1, 'weight' => 0],
			'active' => ['address' => '127.0.0.1', 'port' => 19134, 'priority' => 2, 'weight' => 10],
		], 'weighted'));

		for ($i = 0; $i < 20; ++$i) {
			self::assertSame('active', $weighted->select()->getName());
		}
	}

	public function testSelectFallbackOrderAndExclusions() : void
	{
		$settings = new ServerSettings(
			[
				'game-1' => ['address' => '127.0.0.1', 'port' => 19133, 'priority' => 1],
				'game-2' => ['address' => '127.0.0.1', 'port' => 19134, 'priority' => 2],
				'fb-1' => ['address' => '127.0.0.1', 'port' => 19135, 'priority' => 1],
				'lobby-1' => ['address' => '127.0.0.1', 'port' => 19136, 'priority' => 1],
			],
			'priority',
			[
				'games' => ['game-1', 'game-2'],
				'fallback' => ['fb-1'],
				'lobby' => ['lobby-1'],
			],
			'lobby',
			'fallback'
		);

		$manager = new ServerManager($settings);
		$game1 = $manager->get('game-1');
		self::assertNotNull($game1);

		// First tries failed server's own group ('games') -> game-2.
		self::assertSame('game-2', $manager->selectFallback($game1)->getName());

		// If game-2 is also excluded, tries configured fallback group ('fallback') -> fb-1.
		self::assertSame('fb-1', $manager->selectFallback($game1, ['game-2'])->getName());

		// If fallback group is also excluded, tries default selection ('lobby') -> lobby-1.
		self::assertSame('lobby-1', $manager->selectFallback($game1, ['game-2', 'fb-1'])->getName());

		// When nothing is left, throws ServerException.
		$this->expectException(ServerException::class);
		$manager->selectFallback($game1, ['game-2', 'fb-1', 'lobby-1']);
	}

	public function testLegacyConfigWithoutGroupsBehavesAsBefore() : void
	{
		$settings = new ServerSettings([
			'lobby-1' => ['address' => '127.0.0.1', 'port' => 19133, 'priority' => 1],
			'lobby-2' => ['address' => '127.0.0.1', 'port' => 19134, 'priority' => 2],
		], 'priority');

		$manager = new ServerManager($settings);

		self::assertSame('lobby-1', $manager->select()->getName());
		self::assertSame('lobby-2', $manager->selectFallback($manager->get('lobby-1'))->getName());
	}

	public function testNormalizeHostHandlesPortsCaseAndIpv6() : void
	{
		self::assertSame('play.example.com', ServerManager::normalizeHost('Play.Example.COM:19132'));
		self::assertSame('play.example.com', ServerManager::normalizeHost('play.example.com.'));
		self::assertSame('play.example.com', ServerManager::normalizeHost('  PLAY.example.com.:29132  '));
		self::assertSame('127.0.0.1', ServerManager::normalizeHost('127.0.0.1:19132'));
		self::assertSame('2001:db8::1', ServerManager::normalizeHost('[2001:DB8::1]:19132'));
		self::assertSame('::1', ServerManager::normalizeHost('[::1]:29132'));
		self::assertSame('::1', ServerManager::normalizeHost('[::1]'));
		self::assertSame('2001:db8::1', ServerManager::normalizeHost('2001:DB8::1'));
		self::assertSame('::1', ServerManager::normalizeHost('::1'));
		self::assertSame('', ServerManager::normalizeHost('[unclosed'));
		self::assertSame('', ServerManager::normalizeHost(''));
	}

	public function testForcedHostsRoutesToServerGroupOrDefault() : void
	{
		$settings = new ServerSettings(
			[
				'lobby-1' => ['address' => '127.0.0.1', 'port' => 19133, 'priority' => 1],
				'lobby-2' => ['address' => '127.0.0.1', 'port' => 19134, 'priority' => 2],
				'pvp-1' => ['address' => '127.0.0.1', 'port' => 19135, 'priority' => 2],
				'pvp-2' => ['address' => '127.0.0.1', 'port' => 19136, 'priority' => 1],
			],
			'priority',
			[
				'lobby' => ['lobby-1', 'lobby-2'],
				'pvp' => ['pvp-1', 'pvp-2'],
			],
			'lobby',
			null,
			[
				'direct.example.com' => 'lobby-2',
				'PVP.Example.COM' => 'pvp',
				'[2001:db8::1]' => 'pvp-1',
				'broken.example.com' => 'does-not-exist',
			]
		);

		$manager = new ServerManager($settings);

		// Direct server match (case-insensitive, strips port).
		self::assertSame('lobby-2', $manager->selectForHost('DIRECT.example.com:19132')->getName());

		// Group match uses group selection strategy (priority -> pvp-2).
		self::assertSame('pvp-2', $manager->selectForHost('pvp.example.com:29132')->getName());
		self::assertSame('pvp-1', $manager->selectForHost('pvp.example.com:29132', ['pvp-2'])->getName());

		// IPv6 host match with and without brackets/port.
		self::assertSame('pvp-1', $manager->selectForHost('[2001:DB8::1]:19132')->getName());
		self::assertSame('pvp-1', $manager->selectForHost('2001:db8::1')->getName());

		// Unknown or misconfigured hosts use default selection (lobby -> lobby-1).
		self::assertSame('lobby-1', $manager->selectForHost('unknown.example.com:19132')->getName());
		self::assertSame('lobby-1', $manager->selectForHost('broken.example.com:19132')->getName());
		self::assertSame('lobby-1', $manager->selectForHost(null)->getName());
		self::assertSame('lobby-1', $manager->selectForHost('')->getName());
	}
}
