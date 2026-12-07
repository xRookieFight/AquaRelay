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
use aquarelay\ProxyServer;
use ReflectionClass;
use ReflectionMethod;
use function array_filter;
use function array_values;
use function count;
use function get_class;
use function is_subclass_of;
use function preg_match;
use function strtolower;
use function usort;

class HandlerList {

	/** @var array<string, list<RegisteredListener>> */
	private static array $handlers = [];

	private static ?\Logger $logger = null;

	private static int $registrationCounter = 0;

	public static function setLogger(?\Logger $logger) : void {
		self::$logger = $logger;
	}

	/**
	 * Registers all public methods in a Listener class that accept an Event.
	 */
	public static function register(Listener $listener, ?Plugin $owner = null) : void {
		$reflection = new ReflectionClass($listener);
		$modifiedEvents = [];

		foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
			if ($method->isStatic() || $method->isConstructor()) {
				continue;
			}

			$parameters = $method->getParameters();
			if (count($parameters) !== 1) {
				continue;
			}

			$paramType = $parameters[0]->getType();
			if (!$paramType instanceof \ReflectionNamedType || $paramType->isBuiltin()) {
				continue;
			}

			$eventClass = $paramType->getName();
			if (!is_subclass_of($eventClass, Event::class)) {
				continue;
			}

			[$priority, $handleCancelled] = self::resolveHandlerOptions($method);
			$closure = $method->getClosure($listener);

			self::$handlers[$eventClass][] = new RegisteredListener(
				$listener,
				$closure,
				$priority,
				$handleCancelled,
				$owner,
				self::$registrationCounter++
			);
			$modifiedEvents[$eventClass] = true;
		}

		foreach ($modifiedEvents as $eventClass => $_) {
			usort(
				self::$handlers[$eventClass],
				static fn(RegisteredListener $a, RegisteredListener $b) : int => ($a->priority->value <=> $b->priority->value) ?: ($a->order <=> $b->order)
			);
		}
	}

	/**
	 * Returns true if at least one listener is registered for the given event class.
	 */
	public static function hasHandlers(string $eventClass) : bool {
		return isset(self::$handlers[$eventClass]);
	}

	/**
	 * Executing this is fast because it iterates over a pre-sorted list of closures.
	 */
	public static function callEvent(Event $event) : void {
		$type = get_class($event);

		if (!isset(self::$handlers[$type])) {
			return;
		}

		foreach (self::$handlers[$type] as $entry) {
			if ($event instanceof Cancellable && $event->isCancelled() && !$entry->handleCancelled) {
				continue;
			}

			try {
				($entry->closure)($event);
			} catch (\Throwable $e) {
				$logger = self::$logger ?? ProxyServer::getInstance()?->getLogger();
				if ($logger !== null) {
					$logger->error("Unhandled exception handling event {$event->getEventName()}: " . $e->getMessage());
					$logger->logException($e);
				}
			}
		}
	}

	/**
	 * Removes all handlers registered for the given listener object.
	 */
	public static function unregister(Listener $listener) : void {
		foreach (self::$handlers as $eventClass => $entries) {
			$filtered = array_values(array_filter(
				$entries,
				static fn(RegisteredListener $entry) : bool => $entry->listener !== $listener
			));

			if ($filtered === []) {
				unset(self::$handlers[$eventClass]);
			} else {
				self::$handlers[$eventClass] = $filtered;
			}
		}
	}

	/**
	 * Removes all handlers owned by the given plugin.
	 */
	public static function unregisterPlugin(Plugin $plugin) : void {
		foreach (self::$handlers as $eventClass => $entries) {
			$filtered = array_values(array_filter(
				$entries,
				static fn(RegisteredListener $entry) : bool => $entry->owner !== $plugin
			));

			if ($filtered === []) {
				unset(self::$handlers[$eventClass]);
			} else {
				self::$handlers[$eventClass] = $filtered;
			}
		}
	}

	public static function unregisterAll() : void {
		self::$handlers = [];
		self::$registrationCounter = 0;
	}

	/**
	 * @return array{EventPriority, bool}
	 */
	private static function resolveHandlerOptions(ReflectionMethod $method) : array {
		$attributes = $method->getAttributes(EventHandler::class);
		if ($attributes !== []) {
			$attr = $attributes[0]->newInstance();
			return [$attr->priority, $attr->handleCancelled];
		}

		$priority = EventPriority::NORMAL;
		$handleCancelled = false;

		$docComment = $method->getDocComment();
		if ($docComment !== false) {
			if (preg_match('/@priority\s+(\S+)/i', $docComment, $matches) === 1) {
				$parsed = EventPriority::fromName($matches[1]);
				if ($parsed !== null) {
					$priority = $parsed;
				}
			}

			if (preg_match('/@handleCancelled(?:\s+(true|false))?/i', $docComment, $matches) === 1) {
				$handleCancelled = !isset($matches[1]) || strtolower($matches[1]) !== 'false';
			} elseif (preg_match('/@ignoreCancelled\s+(true|false)/i', $docComment, $matches) === 1) {
				$handleCancelled = strtolower($matches[1]) === 'false';
			}
		}

		return [$priority, $handleCancelled];
	}
}
