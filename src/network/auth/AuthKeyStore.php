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

namespace aquarelay\network\auth;

use aquarelay\utils\JWTException;
use aquarelay\utils\JWTUtils;
use pmmp\thread\Thread;
use pocketmine\snooze\SleeperHandler;
use pocketmine\snooze\SleeperHandlerEntry;
use function count;
use function is_array;
use function is_string;
use function json_decode;
use function microtime;

/**
 * Keeps the signing keys of the Minecraft authorization service. They are downloaded on startup and again when a
 * player shows up with a key we don't know, since the service replaces them from time to time.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class AuthKeyStore
{
	private const REFRESH_INTERVAL_SECONDS = 300;
	private const RETRY_INTERVAL_SECONDS = 10;

	/** @var AuthKey[] */
	private array $keys = [];
	/** @var array<int, array{string, \Closure(?AuthKey) : void}> */
	private array $waiting = [];
	private ?AuthKeyFetchThread $thread = null;
	private float $nextFetch = 0.0;
	private SleeperHandlerEntry $sleeperEntry;

	public function __construct(private readonly \Logger $logger, SleeperHandler $sleeper)
	{
		$this->sleeperEntry = $sleeper->addNotifier($this->onFetched(...));
	}

	/**
	 * Returns false if there never was a successful download, so no token can be checked at all.
	 */
	public function hasKeys() : bool
	{
		return $this->keys !== [];
	}

	/**
	 * The callback gets null if the key doesn't exist. It runs right away unless the keys have to be downloaded first.
	 *
	 * @param \Closure(?AuthKey) : void $callback
	 */
	public function requestKey(string $keyId, \Closure $callback) : void
	{
		$key = $this->keys[$keyId] ?? null;
		if ($key === null) {
			$this->fetch();
			if ($this->thread !== null) {
				$this->waiting[] = [$keyId, $callback];

				return;
			}
		}
		$callback($key);
	}

	/**
	 * Does nothing if the last download was only a moment ago, made up key IDs would keep us busy otherwise.
	 */
	public function fetch() : void
	{
		if ($this->thread !== null || microtime(true) < $this->nextFetch) {
			return;
		}
		$this->thread = new AuthKeyFetchThread($this->sleeperEntry);
		$this->thread->start(Thread::INHERIT_NONE);
	}

	private function onFetched() : void
	{
		$thread = $this->thread;
		if ($thread === null || !$thread->isFinished()) {
			return;
		}
		$thread->join();
		$this->thread = null;

		$issuer = $thread->getIssuer();
		$keys = $thread->getKeys();
		$parsed = $issuer !== null && $keys !== null ? self::parseKeys($issuer, $keys) : [];
		if ($parsed !== []) {
			$this->keys = $parsed;
			$this->logger->debug('Downloaded ' . count($parsed) . ' authentication keys');
		} else {
			$this->logger->error('Failed to download the authentication keys of Minecraft: ' . ($thread->getError() ?? 'no usable keys in the response'));
		}
		$this->nextFetch = microtime(true) + ($parsed !== [] ? self::REFRESH_INTERVAL_SECONDS : self::RETRY_INTERVAL_SECONDS);

		$waiting = $this->waiting;
		$this->waiting = [];
		foreach ($waiting as [$keyId, $callback]) {
			$callback($this->keys[$keyId] ?? null);
		}
	}

	/**
	 * @return AuthKey[] indexed by key ID
	 */
	public static function parseKeys(string $issuer, string $json) : array
	{
		$data = json_decode($json, true);
		$result = [];
		foreach (is_array($data) && is_array($data['keys'] ?? null) ? $data['keys'] : [] as $key) {
			if (!is_array($key) || ($key['kty'] ?? null) !== 'RSA' || ($key['use'] ?? null) !== 'sig') {
				continue;
			}
			$id = $key['kid'] ?? null;
			$modulus = $key['n'] ?? null;
			$exponent = $key['e'] ?? null;
			if (!is_string($id) || !is_string($modulus) || !is_string($exponent)) {
				continue;
			}
			try {
				$result[$id] = new AuthKey($issuer, JWTUtils::rsaKeyToDer($modulus, $exponent));
			} catch (JWTException) {
				continue;
			}
		}

		return $result;
	}
}
