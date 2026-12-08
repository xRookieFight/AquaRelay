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

namespace aquarelay\network\channel;

use aquarelay\network\encryption\EncryptionContext;
use aquarelay\network\encryption\EncryptionException;
use function pack;
use function serialize;
use function substr;
use function unpack;
use function unserialize;

/**
 * What a network thread does with the batches of one connection before the main thread gets them, and after it sent
 * them.
 */
final class GameChannel
{
	private ?EncryptionContext $encryption = null;
	private ?string $nextKey = null;
	private ?BatchFilter $filter = null;
	private int $filterId = 0;

	public function enableEncryption(string $key) : void
	{
		$this->encryption = EncryptionContext::fakeGCM($key);
	}

	/**
	 * Sends one more batch without encryption, the one that tells the other side about it.
	 */
	public function enableEncryptionAfterNextBatch(string $key) : void
	{
		$this->nextKey = $key;
	}

	/**
	 * @param string $data what encodeFilter() returned
	 */
	public function setFilter(string $data) : void
	{
		/** @var array{1: int} $id */
		$id = unpack('N', $data);
		$this->filterId = $id[1];

		$filter = substr($data, 4);
		$this->filter = $filter !== '' ? unserialize($filter) : null;
	}

	public static function encodeFilter(int $id, ?BatchFilter $filter) : string
	{
		return pack('N', $id) . ($filter !== null ? serialize($filter) : '');
	}

	public function encrypt(string $payload) : string
	{
		if ($this->nextKey !== null) {
			$this->enableEncryption($this->nextKey);
			$this->nextKey = null;

			return $payload;
		}

		return $this->encryption !== null ? $this->encryption->encrypt($payload) : $payload;
	}

	/**
	 * @throws EncryptionException
	 */
	public function decrypt(string $payload) : string
	{
		return $this->encryption !== null ? $this->encryption->decrypt($payload) : $payload;
	}

	/**
	 * Returns the decrypted batch encoded for the main thread if the filter lets it pass, or null if the main thread has
	 * to handle its packets.
	 */
	public function encodePassing(string $payload) : ?string
	{
		$count = $this->filter?->countPassing($payload);

		return $count !== null ? pack('NN', $this->filterId, $count) . $payload : null;
	}

	/**
	 * @return array{int, int, string} ID of the filter, number of packets and the batch itself
	 */
	public static function decodePassing(string $data) : array
	{
		/** @var array{1: int, 2: int} $header */
		$header = unpack('N2', $data);

		return [$header[1], $header[2], substr($data, 8)];
	}
}
