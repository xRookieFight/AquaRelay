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

use function max;

final class NetworkSettings
{
	public const DEFAULT_LOGIN_TIMEOUT = 30;
	public const DEFAULT_MAX_CONNECTIONS_PER_ADDRESS = 10;
	public const DEFAULT_MAX_PACKETS_PER_SECOND = 500;
	public const DEFAULT_BACKEND_CONNECT_TIMEOUT = 10;
	public const DEFAULT_BACKEND_CONNECT_ATTEMPTS = 2;

	public function __construct(
		private string $bindAddress,
		private int $bindPort,
		private int $batchThreshold,
		private int $compressionLevel,
		private int $maxMtu,
		private NetherNetSettings $netherNetSettings = new NetherNetSettings(),
		private bool $encryption = true,
		private int $loginTimeout = self::DEFAULT_LOGIN_TIMEOUT,
		private int $maxConnectionsPerAddress = self::DEFAULT_MAX_CONNECTIONS_PER_ADDRESS,
		private int $maxPacketsPerSecond = self::DEFAULT_MAX_PACKETS_PER_SECOND,
		private string $forwardingSecret = '',
		private int $backendConnectTimeout = self::DEFAULT_BACKEND_CONNECT_TIMEOUT,
		private int $backendConnectAttempts = self::DEFAULT_BACKEND_CONNECT_ATTEMPTS
	) {
		$this->backendConnectTimeout = max(1, $this->backendConnectTimeout);
		$this->backendConnectAttempts = max(1, $this->backendConnectAttempts);
	}

	public function getBindAddress() : string
	{
		return $this->bindAddress;
	}

	public function setBindAddress(string $bindAddress) : void
	{
		$this->bindAddress = $bindAddress;
	}

	public function getBindPort() : int
	{
		return $this->bindPort;
	}

	public function setBindPort(int $bindPort) : void
	{
		$this->bindPort = $bindPort;
	}

	public function getBatchThreshold() : int
	{
		return $this->batchThreshold;
	}

	public function setBatchThreshold(int $batchThreshold) : void
	{
		$this->batchThreshold = $batchThreshold;
	}

	public function getCompressionLevel() : int
	{
		return $this->compressionLevel;
	}

	public function setCompressionLevel(int $compressionLevel) : void
	{
		$this->compressionLevel = $compressionLevel;
	}

	public function getMaxMtu() : int
	{
		return $this->maxMtu;
	}

	public function setMaxMtu(int $maxMtu) : void
	{
		$this->maxMtu = $maxMtu;
	}

	public function getNetherNetSettings() : NetherNetSettings
	{
		return $this->netherNetSettings;
	}

	/**
	 * Returns whether the traffic of RakNet players is encrypted. NetherNet always encrypts on its own.
	 */
	public function isEncryptionEnabled() : bool
	{
		return $this->encryption;
	}

	public function setEncryptionEnabled(bool $encryption) : void
	{
		$this->encryption = $encryption;
	}

	/**
	 * Returns the number of seconds a player has to finish the login, 0 if there is no limit.
	 */
	public function getLoginTimeout() : int
	{
		return $this->loginTimeout;
	}

	public function setLoginTimeout(int $loginTimeout) : void
	{
		$this->loginTimeout = $loginTimeout;
	}

	/**
	 * Returns 0 if there is no limit.
	 */
	public function getMaxConnectionsPerAddress() : int
	{
		return $this->maxConnectionsPerAddress;
	}

	public function setMaxConnectionsPerAddress(int $maxConnectionsPerAddress) : void
	{
		$this->maxConnectionsPerAddress = $maxConnectionsPerAddress;
	}

	/**
	 * Returns 0 if there is no limit.
	 */
	public function getMaxPacketsPerSecond() : int
	{
		return $this->maxPacketsPerSecond;
	}

	public function setMaxPacketsPerSecond(int $maxPacketsPerSecond) : void
	{
		$this->maxPacketsPerSecond = $maxPacketsPerSecond;
	}

	/**
	 * Returns an empty string if the identity of players is forwarded to backends without a signature.
	 */
	public function getForwardingSecret() : string
	{
		return $this->forwardingSecret;
	}

	public function setForwardingSecret(string $forwardingSecret) : void
	{
		$this->forwardingSecret = $forwardingSecret;
	}

	/**
	 * Returns how many seconds a backend connection attempt may take before timing out.
	 */
	public function getBackendConnectTimeout() : int
	{
		return $this->backendConnectTimeout;
	}

	public function setBackendConnectTimeout(int $backendConnectTimeout) : void
	{
		$this->backendConnectTimeout = max(1, $backendConnectTimeout);
	}

	/**
	 * Returns the maximum number of attempts made when connecting to a backend.
	 */
	public function getBackendConnectAttempts() : int
	{
		return $this->backendConnectAttempts;
	}

	public function setBackendConnectAttempts(int $backendConnectAttempts) : void
	{
		$this->backendConnectAttempts = max(1, $backendConnectAttempts);
	}
}
