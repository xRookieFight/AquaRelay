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

namespace aquarelay\network\backend;

use function chr;
use function ord;
use function pack;
use function strrpos;
use function substr;
use function unpack;

/**
 * What the main thread and a backend thread tell each other about one connection.
 */
final readonly class BackendMessage
{
	/** Main thread: connect to the address in the data. Backend thread: the connection is up. */
	public const OPEN = 0;
	/** Carries one batch in either direction. */
	public const PACKET = 1;
	/** Main thread: hang up. Backend thread: the connection is gone, the data says why. */
	public const CLOSE = 2;
	/** Main thread only, ends the thread. */
	public const SHUTDOWN = 3;
	/** Main thread only, encrypts everything from now on with the key in the data. */
	public const ENCRYPT = 4;
	/** Main thread only, sets the filter in the data. */
	public const FILTER = 5;
	/** Backend thread only, a batch that passed the filter. */
	public const PASSED = 6;

	public function __construct(
		public int $type,
		public int $connectionId,
		public string $data = ''
	) {}

	public static function connect(int $connectionId, string $host, int $port) : self
	{
		return new self(self::OPEN, $connectionId, "$host:$port");
	}

	/**
	 * @return array{string, int}
	 */
	public function getAddress() : array
	{
		// the host can be an IPv6 address, only the last colon is ours
		$separator = (int) strrpos($this->data, ':');

		return [substr($this->data, 0, $separator), (int) substr($this->data, $separator + 1)];
	}

	public function encode() : string
	{
		return chr($this->type) . pack('J', $this->connectionId) . $this->data;
	}

	public static function decode(string $message) : self
	{
		/** @var array{1: int} $connectionId */
		$connectionId = unpack('J', $message, 1);

		return new self(ord($message[0]), $connectionId[1], substr($message, 9));
	}
}
