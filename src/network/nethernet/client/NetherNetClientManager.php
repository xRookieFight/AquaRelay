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

namespace aquarelay\network\nethernet\client;

use altay\netherlib\NetherNetException;
use altay\netherlib\NetherNetServer;
use altay\netherlib\ServerData;
use altay\netherlib\ServerListener;
use aquarelay\network\encryption\EncryptionUtils;
use aquarelay\network\NetworkException;
use function extension_loaded;
use function file_put_contents;
use function random_int;
use function str_contains;
use function sys_get_temp_dir;
use function tempnam;
use function trim;
use function unlink;
use const PHP_INT_MAX;

/**
 * Dials backends over NetherNet. All players share one transport, which starts with the first dial.
 */
final class NetherNetClientManager implements ServerListener
{
	private const HANDSHAKE_TIMEOUT_SECONDS = 15;

	private ?NetherNetServer $server = null;

	/** @var BackendNetherClient[] */
	private array $clients = [];

	public function __construct(
		private \Logger $logger,
		private bool $verboseLogging
	) {}

	/**
	 * Returns the ID of the new session.
	 *
	 * @throws NetworkException
	 * @throws NetherNetException
	 */
	public function dial(BackendNetherClient $client, string $host, int $port) : int
	{
		$host = trim($host, '[]');
		if (str_contains($host, ':')) {
			$host = "[$host]";
		}

		$sessionId = $this->getServer()->dialEndpoint("http://$host:$port")->getId();
		$this->clients[$sessionId] = $client;

		return $sessionId;
	}

	public function sendPacket(int $sessionId, string $payload) : void
	{
		$this->server?->sendPacket($sessionId, $payload, true);
	}

	public function close(int $sessionId) : void
	{
		unset($this->clients[$sessionId]);
		$this->server?->closeSession($sessionId);
	}

	public function tick() : void
	{
		$this->server?->tick();
	}

	public function shutdown() : void
	{
		$this->clients = [];
		$this->server?->shutdown();
		$this->server = null;
	}

	private function getServer() : NetherNetServer
	{
		if ($this->server !== null) {
			return $this->server;
		}
		if (!extension_loaded('datachannel')) {
			throw new NetworkException('The datachannel PHP extension is required to connect over NetherNet');
		}

		// backends compare the key that signs the connection with the one in the login, so both have to be ours
		$keyPath = tempnam(sys_get_temp_dir(), 'aquarelay');
		if ($keyPath === false) {
			throw new NetworkException('Failed to create a temporary file for the identity key');
		}

		try {
			if (file_put_contents($keyPath, EncryptionUtils::getPrivateKeyPem()) === false) {
				throw new NetworkException("Failed to write the identity key to $keyPath");
			}

			$server = new NetherNetServer(
				$this->logger,
				random_int(1, PHP_INT_MAX),
				new ServerData(),
				port: 0,
				identityKeyPath: $keyPath,
				verboseLogging: $this->verboseLogging
			);
			$server->setHandshakeTimeout(self::HANDSHAKE_TIMEOUT_SECONDS);
			$server->start($this);
		} finally {
			@unlink($keyPath);
		}

		return $this->server = $server;
	}

	public function onSessionOpen(int $sessionId, string $address, int $port, ?string $authenticatedPublicKey) : void
	{
		$client = $this->clients[$sessionId] ?? null;
		if ($client !== null) {
			$client->onSessionOpen();
		} else {
			// somebody found our discovery socket, this transport only dials out
			$this->server?->closeSession($sessionId);
		}
	}

	public function onSessionClose(int $sessionId, string $reason) : void
	{
		$client = $this->clients[$sessionId] ?? null;
		unset($this->clients[$sessionId]);
		$client?->onSessionClose($reason);
	}

	public function onPacketReceive(int $sessionId, string $payload) : void
	{
		($this->clients[$sessionId] ?? null)?->onPacketReceive($payload);
	}

	public function onPacketAck(int $sessionId, int $receiptId) : void {}

	public function onPingUpdate(int $sessionId, int $pingMS) : void {}

	public function onBandwidthUpdate(int $bytesSentDiff, int $bytesReceivedDiff) : void {}
}
