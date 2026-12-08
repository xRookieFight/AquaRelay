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

namespace aquarelay\network\raklib;

use raklib\server\ServerEventListener;

/**
 * Lets the server decrypt packets before the main thread gets them.
 */
final class RakLibServerListener implements ServerEventListener
{
	private RakLibServer $server;

	public function __construct(private readonly ServerEventListener $mainThread) {}

	public function setServer(RakLibServer $server) : void
	{
		$this->server = $server;
	}

	public function onClientConnect(int $sessionId, string $address, int $port, int $clientID) : void
	{
		$this->mainThread->onClientConnect($this->server->toGlobalId($sessionId), $address, $port, $clientID);
	}

	public function onClientDisconnect(int $sessionId, int $reason) : void
	{
		$this->server->closeChannel($sessionId);
		$this->mainThread->onClientDisconnect($this->server->toGlobalId($sessionId), $reason);
	}

	public function onPacketReceive(int $sessionId, string $packet) : void
	{
		$message = $this->server->receive($sessionId, $packet);
		if ($message !== null) {
			$this->mainThread->onPacketReceive($this->server->toGlobalId($sessionId), $message);
		}
	}

	public function onRawPacketReceive(string $address, int $port, string $payload) : void
	{
		$this->mainThread->onRawPacketReceive($address, $port, $payload);
	}

	public function onPacketAck(int $sessionId, int $identifierACK) : void
	{
		$this->mainThread->onPacketAck($this->server->toGlobalId($sessionId), $identifierACK);
	}

	public function onBandwidthStatsUpdate(int $bytesSentDiff, int $bytesReceivedDiff) : void
	{
		$this->mainThread->onBandwidthStatsUpdate($bytesSentDiff, $bytesReceivedDiff);
	}

	public function onPingMeasure(int $sessionId, int $pingMS) : void
	{
		$this->mainThread->onPingMeasure($this->server->toGlobalId($sessionId), $pingMS);
	}
}
