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

use function array_fill_keys;
use function array_keys;
use function array_pop;
use function array_search;
use function array_shift;
use function array_slice;
use function implode;

/**
 * Resolves plugin load and enable order from hard and soft dependencies.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class PluginDependencyResolver
{
	/**
	 * Resolves dependency order for a set of plugin descriptions.
	 *
	 * @param array<string, PluginDescription> $descriptions
	 * @param list<string>                     $alreadyLoaded
	 *
	 * @return array{order: list<string>, errors: array<string, string>}
	 */
	public static function resolve(array $descriptions, array $alreadyLoaded = []) : array
	{
		$alreadyLoadedMap = array_fill_keys($alreadyLoaded, true);
		$knownNames = $alreadyLoadedMap + array_fill_keys(array_keys($descriptions), true);
		$remaining = $descriptions;
		$errors = [];

		do {
			$changed = false;
			foreach ($remaining as $name => $desc) {
				foreach ($desc->getDependencies() as $dep) {
					if ($dep === $name) {
						$errors[$name] = "Circular dependency detected: {$name} -> {$name}";
						unset($remaining[$name]);
						$changed = true;
						break;
					}

					if (!isset($knownNames[$dep])) {
						$errors[$name] = "Missing required dependency '{$dep}'";
						unset($remaining[$name]);
						$changed = true;
						break;
					}

					if (!isset($remaining[$dep]) && !isset($alreadyLoadedMap[$dep])) {
						$errors[$name] = "Required dependency '{$dep}' could not be loaded";
						unset($remaining[$name]);
						$changed = true;
						break;
					}
				}
			}
		} while ($changed);

		// Kahn's algorithm on hard dependencies alone separates valid plugins from cycles.
		$hardEdges = [];
		$hardInDegree = [];
		foreach ($remaining as $name => $desc) {
			$hardInDegree[$name] = 0;
			$hardEdges[$name] = [];
		}

		foreach ($remaining as $name => $desc) {
			foreach ($desc->getDependencies() as $dep) {
				if (!isset($remaining[$dep])) {
					continue;
				}
				if (!isset($hardEdges[$dep][$name])) {
					$hardEdges[$dep][$name] = true;
					$hardInDegree[$name]++;
				}
			}
		}

		$queue = [];
		foreach ($hardInDegree as $name => $degree) {
			if ($degree === 0) {
				$queue[] = $name;
			}
		}

		$acyclic = [];
		while ($queue !== []) {
			$current = array_shift($queue);
			$acyclic[$current] = true;

			foreach (array_keys($hardEdges[$current]) as $dependent) {
				$hardInDegree[$dependent]--;
				if ($hardInDegree[$dependent] === 0) {
					$queue[] = $dependent;
				}
			}
		}

		foreach (array_keys($remaining) as $name) {
			if (!isset($acyclic[$name])) {
				$cycle = self::findCycle($name, $remaining);
				if ($cycle !== null) {
					$errors[$name] = 'Circular dependency detected: ' . implode(' -> ', $cycle);
				} else {
					$errors[$name] = 'Depends on a circular dependency';
				}
				unset($remaining[$name]);
			}
		}

		// Build final DAG starting from hard edges, then add soft edges that do not introduce a cycle.
		$edges = [];
		foreach (array_keys($remaining) as $name) {
			$edges[$name] = [];
		}

		foreach ($remaining as $name => $desc) {
			foreach ($desc->getDependencies() as $dep) {
				if (isset($remaining[$dep])) {
					$edges[$dep][$name] = true;
				}
			}
		}

		foreach ($remaining as $name => $desc) {
			foreach ($desc->getSoftDependencies() as $softDep) {
				if ($softDep === $name || !isset($remaining[$softDep])) {
					continue;
				}
				if (isset($edges[$softDep][$name])) {
					continue;
				}
				if (!self::isReachable($edges, $name, $softDep)) {
					$edges[$softDep][$name] = true;
				}
			}
		}

		$inDegree = [];
		foreach (array_keys($remaining) as $name) {
			$inDegree[$name] = 0;
		}
		foreach ($edges as $dependents) {
			foreach (array_keys($dependents) as $dependent) {
				$inDegree[$dependent]++;
			}
		}

		$ready = [];
		foreach ($inDegree as $name => $degree) {
			if ($degree === 0) {
				$ready[] = $name;
			}
		}

		$order = [];
		while ($ready !== []) {
			$current = array_shift($ready);
			$order[] = $current;

			foreach (array_keys($edges[$current]) as $dependent) {
				$inDegree[$dependent]--;
				if ($inDegree[$dependent] === 0) {
					$ready[] = $dependent;
				}
			}
		}

		return [
			'order' => $order,
			'errors' => $errors,
		];
	}

	/**
	 * @param array<string, array<string, true>> $edges
	 */
	private static function isReachable(array $edges, string $from, string $target) : bool
	{
		$visited = [$from => true];
		$queue = [$from];

		while ($queue !== []) {
			$node = array_shift($queue);
			foreach (array_keys($edges[$node] ?? []) as $next) {
				if ($next === $target) {
					return true;
				}
				if (!isset($visited[$next])) {
					$visited[$next] = true;
					$queue[] = $next;
				}
			}
		}

		return false;
	}

	/**
	 * Traces a dependency cycle reachable from the given plugin name.
	 *
	 * @param array<string, PluginDescription> $remaining
	 *
	 * @return list<string>|null
	 */
	private static function findCycle(string $start, array $remaining) : ?array
	{
		$path = [];
		$visited = [];

		return self::dfsCycle($start, $remaining, $path, $visited);
	}

	/**
	 * @param array<string, PluginDescription> $remaining
	 * @param list<string>                     $path
	 * @param array<string, bool>              $visited
	 *
	 * @return list<string>|null
	 */
	private static function dfsCycle(string $node, array $remaining, array &$path, array &$visited) : ?array
	{
		$idx = array_search($node, $path, true);
		if ($idx !== false) {
			$cycle = array_slice($path, $idx);
			$cycle[] = $node;
			return $cycle;
		}

		if (isset($visited[$node])) {
			return null;
		}

		$visited[$node] = true;
		$path[] = $node;

		foreach ($remaining[$node]->getDependencies() as $dep) {
			if (!isset($remaining[$dep])) {
				continue;
			}
			$found = self::dfsCycle($dep, $remaining, $path, $visited);
			if ($found !== null) {
				return $found;
			}
		}

		array_pop($path);
		return null;
	}
}
