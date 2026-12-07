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

use altay\netherlib\ipc\InterThreadChannelWriter;
use pmmp\thread\ThreadSafeArray;
use pocketmine\snooze\SleeperNotifier;

final class PthreadsChannelWriter implements InterThreadChannelWriter
{
	/**
	 * @param SleeperNotifier|null $notifier wakes up the thread that reads the channel
	 */
	public function __construct(
		private ThreadSafeArray $buffer,
		private ?SleeperNotifier $notifier = null
	) {}

	public function write(string $str) : void
	{
		$this->buffer[] = $str;
		$this->notifier?->wakeupSleeper();
	}
}
