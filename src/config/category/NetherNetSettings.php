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

use altay\netherlib\NetherNetServer;
use function array_filter;
use function array_map;
use function array_values;
use function is_bool;
use function strval;

/**
 * The values as they are in the config. NetherNetServerFactory checks them against the rest of the setup.
 */
final readonly class NetherNetSettings
{
	/**
	 * @param bool|null $requireIdentity    null follows xbox-auth
	 * @param string[]  $iceServers
	 * @param string[]  $interfaces
	 * @param string[]  $advertiseAddresses
	 */
	public function __construct(
		private bool $enabled = true,
		private int $discoveryPort = NetherNetServer::DISCOVERY_PORT,
		private int $signallingPort = 0,
		private int $udpPort = 0,
		private string $udpPortRange = '',
		private ?bool $requireIdentity = null,
		private array $iceServers = [],
		private string $iceUsername = '',
		private string $icePassword = '',
		private bool $relayOnly = false,
		private array $interfaces = [],
		private array $advertiseAddresses = [],
		private string $identityKey = '',
		private string $identityDomain = '',
		private string $tlsCertificate = '',
		private string $tlsKey = '',
		private int $maxPendingNegotiations = 64,
		private int $maxNegotiationsPerAddress = 32,
		private int $handshakeTimeout = NetherNetServer::DEFAULT_HANDSHAKE_TIMEOUT,
		private bool $verboseLogging = false
	) {}

	/**
	 * @param array<string, mixed> $data the nethernet section, missing keys get their default
	 */
	public static function fromArray(array $data) : self
	{
		$requireIdentity = $data['require-identity'] ?? null;

		return new self(
			(bool) ($data['enabled'] ?? true),
			(int) ($data['discovery-port'] ?? NetherNetServer::DISCOVERY_PORT),
			(int) ($data['signalling-port'] ?? 0),
			(int) ($data['udp-port'] ?? 0),
			(string) ($data['udp-port-range'] ?? ''),
			is_bool($requireIdentity) ? $requireIdentity : null,
			self::stringList($data['ice-servers'] ?? []),
			(string) ($data['ice-username'] ?? ''),
			(string) ($data['ice-password'] ?? ''),
			(bool) ($data['relay-only'] ?? false),
			self::stringList($data['interfaces'] ?? []),
			self::stringList($data['advertise-addresses'] ?? []),
			(string) ($data['identity-key'] ?? ''),
			(string) ($data['identity-domain'] ?? ''),
			(string) ($data['tls-certificate'] ?? ''),
			(string) ($data['tls-key'] ?? ''),
			(int) ($data['max-pending-negotiations'] ?? 64),
			(int) ($data['max-negotiations-per-address'] ?? 32),
			(int) ($data['handshake-timeout'] ?? NetherNetServer::DEFAULT_HANDSHAKE_TIMEOUT),
			(bool) ($data['verbose-logging'] ?? false)
		);
	}

	/**
	 * @return string[]
	 */
	private static function stringList(mixed $value) : array
	{
		return array_values(array_filter(array_map(strval(...), (array) $value), fn(string $entry) => $entry !== ''));
	}

	public function isEnabled() : bool { return $this->enabled; }

	public function getDiscoveryPort() : int { return $this->discoveryPort; }

	/** Returns 0 when signalling should use the bind port. */
	public function getSignallingPort() : int { return $this->signallingPort; }

	/** Returns 0 when every player should get a media port of their own. */
	public function getUdpPort() : int { return $this->udpPort; }

	public function getUdpPortRange() : string { return $this->udpPortRange; }

	/** Returns null when it should follow xbox-auth. */
	public function getRequireIdentity() : ?bool { return $this->requireIdentity; }

	/** @return string[] */
	public function getIceServers() : array { return $this->iceServers; }

	public function getIceUsername() : string { return $this->iceUsername; }

	public function getIcePassword() : string { return $this->icePassword; }

	public function isRelayOnly() : bool { return $this->relayOnly; }

	/** @return string[] */
	public function getInterfaces() : array { return $this->interfaces; }

	/** @return string[] */
	public function getAdvertiseAddresses() : array { return $this->advertiseAddresses; }

	public function getIdentityKey() : string { return $this->identityKey; }

	public function getIdentityDomain() : string { return $this->identityDomain; }

	public function getTlsCertificate() : string { return $this->tlsCertificate; }

	public function getTlsKey() : string { return $this->tlsKey; }

	public function getMaxPendingNegotiations() : int { return $this->maxPendingNegotiations; }

	public function getMaxNegotiationsPerAddress() : int { return $this->maxNegotiationsPerAddress; }

	public function getHandshakeTimeout() : int { return $this->handshakeTimeout; }

	public function isVerboseLogging() : bool { return $this->verboseLogging; }
}
