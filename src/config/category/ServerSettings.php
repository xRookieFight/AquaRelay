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

namespace aquarelay\config\category;

final class ServerSettings
{
	/**
	 * @param array<string, mixed>  $servers
	 * @param array<string, mixed>  $groups
	 * @param array<string, string> $forcedHosts
	 */
	public function __construct(
		private array $servers,
		private string $selectionStrategy,
		private array $groups = [],
		private ?string $defaultGroup = null,
		private ?string $fallbackGroup = null,
		private array $forcedHosts = []
	) {}

	/**
	 * @return array<string, mixed>
	 */
	public function getServers() : array
	{
		return $this->servers;
	}

	/**
	 * @param array<string, mixed> $servers
	 */
	public function setServers(array $servers) : void
	{
		$this->servers = $servers;
	}

	public function getSelectionStrategy() : string
	{
		return $this->selectionStrategy;
	}

	public function setSelectionStrategy(string $strategy) : void
	{
		$this->selectionStrategy = $strategy;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getGroups() : array
	{
		return $this->groups;
	}

	/**
	 * @param array<string, mixed> $groups
	 */
	public function setGroups(array $groups) : void
	{
		$this->groups = $groups;
	}

	public function getDefaultGroup() : ?string
	{
		return $this->defaultGroup;
	}

	public function setDefaultGroup(?string $defaultGroup) : void
	{
		$this->defaultGroup = $defaultGroup;
	}

	public function getFallbackGroup() : ?string
	{
		return $this->fallbackGroup;
	}

	public function setFallbackGroup(?string $fallbackGroup) : void
	{
		$this->fallbackGroup = $fallbackGroup;
	}

	/**
	 * @return array<string, string>
	 */
	public function getForcedHosts() : array
	{
		return $this->forcedHosts;
	}

	/**
	 * @param array<string, string> $forcedHosts
	 */
	public function setForcedHosts(array $forcedHosts) : void
	{
		$this->forcedHosts = $forcedHosts;
	}
}
