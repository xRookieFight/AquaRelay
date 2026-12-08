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

namespace aquarelay\network\backend\nethernet;

use altay\netherlib\NetherNetServer;
use altay\netherlib\ServerListener;
use aquarelay\network\backend\BackendMessage;

/**
 * Tells the main thread what happens on the NetherNet sessions, under the connection IDs it knows.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class NetherNetBackendListener implements ServerListener
{
	/** @var array<int, int> connection IDs by session ID */
	private array $connections = [];
	/** @var array<int, int> session IDs by connection ID */
	private array $sessions = [];
	private ?NetherNetServer $server = null;

	/**
	 * @param \Closure(BackendMessage) : void $emit
	 */
	public function __construct(private readonly \Closure $emit) {}

	public function setServer(NetherNetServer $server) : void
	{
		$this->server = $server;
	}

	public function add(int $connectionId, int $sessionId) : void
	{
		$this->connections[$sessionId] = $connectionId;
		$this->sessions[$connectionId] = $sessionId;
	}

	public function remove(int $sessionId) : void
	{
		if (isset($this->connections[$sessionId])) {
			unset($this->sessions[$this->connections[$sessionId]], $this->connections[$sessionId]);
		}
	}

	public function getSessionId(int $connectionId) : ?int
	{
		return $this->sessions[$connectionId] ?? null;
	}

	public function isEmpty() : bool
	{
		return $this->connections === [];
	}

	public function onSessionOpen(int $sessionId, string $address, int $port, ?string $authenticatedPublicKey) : void
	{
		if (!isset($this->connections[$sessionId])) {
			// somebody found our discovery socket, this transport only dials out
			$this->server?->closeSession($sessionId);

			return;
		}
		($this->emit)(new BackendMessage(BackendMessage::OPEN, $this->connections[$sessionId]));
	}

	public function onSessionClose(int $sessionId, string $reason) : void
	{
		$connectionId = $this->connections[$sessionId] ?? null;
		if ($connectionId !== null) {
			$this->remove($sessionId);
			($this->emit)(new BackendMessage(BackendMessage::CLOSE, $connectionId, $reason));
		}
	}

	public function onPacketReceive(int $sessionId, string $payload) : void
	{
		if (isset($this->connections[$sessionId])) {
			($this->emit)(new BackendMessage(BackendMessage::PACKET, $this->connections[$sessionId], $payload));
		}
	}

	public function onPacketAck(int $sessionId, int $receiptId) : void {}

	public function onPingUpdate(int $sessionId, int $pingMS) : void {}

	public function onBandwidthUpdate(int $bytesSentDiff, int $bytesReceivedDiff) : void {}
}
