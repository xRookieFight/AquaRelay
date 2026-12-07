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

namespace aquarelay\utils;

use pmmp\thread\Thread;
use pmmp\thread\ThreadSafeArray;
use pocketmine\snooze\SleeperHandlerEntry;
use function dirname;
use function fgets;
use function fopen;
use function trim;

class ConsoleReaderThread extends Thread
{
	public function __construct(
		private ThreadSafeArray $buffer,
		private SleeperHandlerEntry $sleeperEntry
	) {}

	public function run() : void
	{
		require dirname(__DIR__, 2) . '/vendor/autoload.php';

		$stdin = fopen("php://stdin", "r");
		if ($stdin === false) {
			return;
		}
		$notifier = $this->sleeperEntry->createNotifier();

		// there is nothing left to read once the input is closed, which is normal without a terminal
		while (($line = fgets($stdin)) !== false) {
			$trimmed = trim($line);
			if ($trimmed !== "") {
				$this->buffer[] = $trimmed;
				$notifier->wakeupSleeper();
			}
		}
	}
}
