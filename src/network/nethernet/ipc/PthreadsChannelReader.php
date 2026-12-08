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

namespace aquarelay\network\nethernet\ipc;

use altay\netherlib\ipc\InterThreadChannelReader;
use pmmp\thread\ThreadSafeArray;
use function array_pop;
use function array_reverse;

final class PthreadsChannelReader implements InterThreadChannelReader
{
	private const CHUNK_SIZE = 100;

	/** @var string[] in reverse order */
	private array $pending = [];

	public function __construct(private ThreadSafeArray $buffer) {}

	public function read() : ?string
	{
		if ($this->pending === []) {
			// shift() gets slower the longer the queue is, chunk() doesn't
			$this->pending = array_reverse($this->buffer->chunk(self::CHUNK_SIZE));
		}

		return array_pop($this->pending);
	}
}
