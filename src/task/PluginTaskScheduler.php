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

use aquarelay\plugin\Plugin;
use function count;

/**
 * Plugin scoped view of the shared TaskScheduler that tags tasks with their owning plugin.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
class PluginTaskScheduler extends TaskScheduler
{
	public function __construct(
		private readonly TaskScheduler $parent,
		private readonly Plugin $owner
	) {}

	public function scheduleTask(Task $task, ?Plugin $owner = null) : int
	{
		return $this->parent->scheduleTask($task, $owner ?? $this->owner);
	}

	public function cancelTask(int $taskId) : void
	{
		$this->parent->cancelTask($taskId);
	}

	public function cancelTasksByPlugin(Plugin $plugin) : void
	{
		$this->parent->cancelTasksByPlugin($plugin);
	}

	public function cancelAllTasks() : void
	{
		$this->parent->cancelTasksByPlugin($this->owner);
	}

	public function processAll() : void
	{
		$this->parent->processAll();
	}

	public function submitAsyncTask(AsyncTask $task) : int
	{
		return $this->parent->submitAsyncTask($task);
	}

	public function getAsyncPool() : ?AsyncPool
	{
		return $this->parent->getAsyncPool();
	}

	public function getAllTasks() : array
	{
		return $this->parent->getTasksByPlugin($this->owner);
	}

	public function getTasksByPlugin(Plugin $plugin) : array
	{
		return $this->parent->getTasksByPlugin($plugin);
	}

	public function getTaskCount() : int
	{
		return count($this->getAllTasks());
	}

	public function isTaskScheduled(int $taskId) : bool
	{
		return $this->parent->isTaskScheduled($taskId);
	}

	public function shutdown() : void
	{
		$this->parent->shutdown();
	}
}
