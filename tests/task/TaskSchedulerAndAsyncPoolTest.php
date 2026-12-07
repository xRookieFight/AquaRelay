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

namespace aquarelay\task;

use PHPUnit\Framework\TestCase;
use function microtime;
use function usleep;

/**
 * Tests for TaskScheduler one shot, delayed, repeating tasks and AsyncPool worker execution.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class TaskSchedulerAndAsyncPoolTest extends TestCase
{
	public function testScheduleRunsOneShotTaskExactlyOnce() : void
	{
		$scheduler = new TaskScheduler();
		$runs = 0;

		$id = $scheduler->schedule(static function () use (&$runs) : void {
			++$runs;
		});

		self::assertTrue($scheduler->isTaskScheduled($id));
		$scheduler->processAll();
		self::assertSame(1, $runs);
		self::assertFalse($scheduler->isTaskScheduled($id));

		$scheduler->processAll();
		$scheduler->processAll();
		self::assertSame(1, $runs);
	}

	public function testDelayedTaskRunsOnceAfterDelay() : void
	{
		$scheduler = new TaskScheduler();
		$runs = 0;

		$id = $scheduler->scheduleDelayed(static function () use (&$runs) : void {
			++$runs;
		}, 3);

		$scheduler->processAll();
		$scheduler->processAll();
		self::assertSame(0, $runs);
		self::assertTrue($scheduler->isTaskScheduled($id));

		$scheduler->processAll();
		self::assertSame(1, $runs);
		self::assertFalse($scheduler->isTaskScheduled($id));

		$scheduler->processAll();
		self::assertSame(1, $runs);
	}

	public function testRepeatingTaskRepeatsUntilCancelled() : void
	{
		$scheduler = new TaskScheduler();
		$runs = 0;

		$id = $scheduler->scheduleRepeating(static function () use (&$runs) : void {
			++$runs;
		}, 2);

		$scheduler->processAll(); // tick 1
		$scheduler->processAll(); // tick 2 -> run 1
		$scheduler->processAll(); // tick 3
		$scheduler->processAll(); // tick 4 -> run 2

		self::assertSame(2, $runs);
		self::assertTrue($scheduler->isTaskScheduled($id));

		$scheduler->cancelTask($id);
		$scheduler->processAll();
		$scheduler->processAll();

		self::assertSame(2, $runs);
		self::assertFalse($scheduler->isTaskScheduled($id));
	}

	public function testAsyncPoolExecutesTaskReturnsComplexResultAndProgress() : void
	{
		$pool = new AsyncPool(2, -1);

		try {
			self::assertSame([0, 1], $pool->getRunningWorkers());

			$completedResult = null;
			$progressSeen = [];

			$task = new SampleAsyncTask(
				21,
				static function (mixed $result) use (&$completedResult) : void {
					$completedResult = $result;
				},
				static function (mixed $progress) use (&$progressSeen) : void {
					$progressSeen[] = $progress;
				}
			);

			$pool->submitTask($task);
			self::assertTrue($pool->isTaskPending($task));

			$deadline = microtime(true) + 5.0;
			$collected = [];
			while ($collected === [] && microtime(true) < $deadline) {
				$collected = $pool->collectTasks();
				if ($collected === []) {
					usleep(5000);
				}
			}

			self::assertCount(1, $collected);
			self::assertFalse($pool->isTaskPending($task));
			self::assertSame(['halfway', 'done'], $progressSeen);
			self::assertSame(['doubled' => 42], $completedResult);
		} finally {
			$pool->shutdown();
		}

		self::assertSame([], $pool->getRunningWorkers());
	}
}

/**
 * @internal
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class SampleAsyncTask extends AsyncTask
{
	public function __construct(
		private int $input,
		\Closure $onComplete,
		\Closure $onProgress
	) {
		$this->storeLocal('onComplete', $onComplete);
		$this->storeLocal('onProgress', $onProgress);
	}

	public function onRun() : void
	{
		$this->publishProgress('halfway');
		$this->setResult(['doubled' => $this->input * 2]);
		$this->publishProgress('done');
	}

	public function onProgressUpdate(mixed $progress) : void
	{
		/** @var \Closure $cb */
		$cb = $this->fetchLocal('onProgress');
		$cb($progress);
	}

	public function onCompletion() : void
	{
		/** @var \Closure $cb */
		$cb = $this->fetchLocal('onComplete');
		$cb($this->getResult());
	}
}
