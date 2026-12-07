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

use PHPUnit\Framework\TestCase;
use function array_search;

/**
 * Tests for PluginDependencyResolver ordering and error handling.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class PluginDependencyResolverTest extends TestCase
{
	/**
	 * @param list<string> $depend
	 * @param list<string> $softDepend
	 */
	private function makeDesc(string $name, array $depend = [], array $softDepend = []) : PluginDescription
	{
		return PluginDescription::fromYaml([
			'name' => $name,
			'version' => '1.0.0',
			'aquarelay' => '1.0.0',
			'main' => 'Example\\' . $name,
			'depend' => $depend,
			'softdepend' => $softDepend,
		]);
	}

	public function testHardDependencyOrdering() : void
	{
		$result = PluginDependencyResolver::resolve([
			'App' => $this->makeDesc('App', ['Middle']),
			'Middle' => $this->makeDesc('Middle', ['Core']),
			'Core' => $this->makeDesc('Core'),
		]);

		self::assertSame([], $result['errors']);
		self::assertSame(['Core', 'Middle', 'App'], $result['order']);
	}

	public function testSoftDependencyOrdering() : void
	{
		$result = PluginDependencyResolver::resolve([
			'Consumer' => $this->makeDesc('Consumer', [], ['OptionalProvider', 'NotInstalled']),
			'OptionalProvider' => $this->makeDesc('OptionalProvider'),
		]);

		self::assertSame([], $result['errors']);
		self::assertSame(['OptionalProvider', 'Consumer'], $result['order']);
	}

	public function testSoftDependencyCycleDoesNotFail() : void
	{
		$result = PluginDependencyResolver::resolve([
			'A' => $this->makeDesc('A', ['B']),
			'B' => $this->makeDesc('B', [], ['A']),
		]);

		self::assertSame([], $result['errors']);
		self::assertSame(['B', 'A'], $result['order']);
	}

	public function testMutualSoftDependenciesBothLoad() : void
	{
		$result = PluginDependencyResolver::resolve([
			'A' => $this->makeDesc('A', [], ['B']),
			'B' => $this->makeDesc('B', [], ['A']),
		]);

		self::assertSame([], $result['errors']);
		self::assertCount(2, $result['order']);
		self::assertNotFalse(array_search('A', $result['order'], true));
		self::assertNotFalse(array_search('B', $result['order'], true));
	}

	public function testMissingHardDependencyAndTransitiveFailure() : void
	{
		$result = PluginDependencyResolver::resolve([
			'Child' => $this->makeDesc('Child', ['Parent']),
			'Parent' => $this->makeDesc('Parent', ['Ghost']),
			'Standalone' => $this->makeDesc('Standalone'),
		]);

		self::assertSame(['Standalone'], $result['order']);
		self::assertArrayHasKey('Parent', $result['errors']);
		self::assertStringContainsString('Ghost', $result['errors']['Parent']);
		self::assertArrayHasKey('Child', $result['errors']);
		self::assertStringContainsString('Parent', $result['errors']['Child']);
	}

	public function testCircularHardDependencyIsDetectedWithoutBlockingUnrelatedPlugins() : void
	{
		$result = PluginDependencyResolver::resolve([
			'A' => $this->makeDesc('A', ['B']),
			'B' => $this->makeDesc('B', ['C']),
			'C' => $this->makeDesc('C', ['A']),
			'D' => $this->makeDesc('D', ['A']),
			'Healthy' => $this->makeDesc('Healthy'),
		]);

		self::assertSame(['Healthy'], $result['order']);
		self::assertArrayHasKey('A', $result['errors']);
		self::assertArrayHasKey('B', $result['errors']);
		self::assertArrayHasKey('C', $result['errors']);
		self::assertArrayHasKey('D', $result['errors']);
		self::assertStringContainsString('Circular dependency', $result['errors']['A']);
	}

	public function testSelfDependencyIsDetected() : void
	{
		$result = PluginDependencyResolver::resolve([
			'SelfDep' => $this->makeDesc('SelfDep', ['SelfDep']),
		]);

		self::assertSame([], $result['order']);
		self::assertArrayHasKey('SelfDep', $result['errors']);
		self::assertStringContainsString('Circular dependency', $result['errors']['SelfDep']);
	}

	public function testAlreadyLoadedSatisfiesDependency() : void
	{
		$result = PluginDependencyResolver::resolve([
			'Addon' => $this->makeDesc('Addon', ['Preloaded']),
		], ['Preloaded']);

		self::assertSame([], $result['errors']);
		self::assertSame(['Addon'], $result['order']);
	}
}
