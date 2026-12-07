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

namespace aquarelay\network\nethernet;

use altay\netherlib\auth\TokenTrust;
use altay\netherlib\Credentials;
use altay\netherlib\IceServer;
use altay\netherlib\NetherNetServer;
use altay\netherlib\ServerData;
use aquarelay\config\category\NetherNetSettings;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use Symfony\Component\Filesystem\Path;
use function max;
use function preg_match;
use function preg_replace;

/**
 * Everything the server needs, checked on the main thread. It only holds plain values, so it can be
 * serialized and handed to the thread that runs the server.
 */
final readonly class NetherNetServerFactory
{
	/**
	 * @param string[]             $iceServers
	 * @param string[]             $interfaces
	 * @param string[]             $advertiseAddresses
	 * @param array{int, int}|null $udpPortRange
	 */
	private function __construct(
		private int $networkId,
		private string $bindAddress,
		private int $signallingPort,
		private int $discoveryPort,
		private ?int $udpPort,
		private ?array $udpPortRange,
		private string $name,
		private string $subMotd,
		private int $maxPlayers,
		private bool $xboxAuth,
		private bool $requireIdentity,
		private array $iceServers,
		private string $iceUsername,
		private string $icePassword,
		private bool $relayOnly,
		private array $interfaces,
		private array $advertiseAddresses,
		private string $identityKeyPath,
		private string $identityDomain,
		private ?string $tlsCertificatePath,
		private ?string $tlsKeyPath,
		private int $maxPendingNegotiations,
		private int $maxNegotiationsPerAddress,
		private int $handshakeTimeout,
		private bool $verboseLogging
	) {}

	/**
	 * RakNet already holds the UDP side of the bind port, so a setting that would claim it again is dropped.
	 */
	public static function create(
		NetherNetSettings $settings,
		\Logger $logger,
		int $networkId,
		string $dataPath,
		string $bindAddress,
		int $bindPort,
		string $name,
		string $motd,
		string $subMotd,
		int $maxPlayers,
		bool $xboxAuth
	) : self {
		$signallingPort = $settings->getSignallingPort();
		if ($signallingPort < 0 || $signallingPort > 65535) {
			$logger->warning("Invalid NetherNet signalling-port $signallingPort, using $bindPort instead");
			$signallingPort = 0;
		}

		$discoveryPort = $settings->getDiscoveryPort();
		if ($discoveryPort < 1 || $discoveryPort > 65535) {
			$logger->warning("Invalid NetherNet discovery-port $discoveryPort, using " . NetherNetServer::DISCOVERY_PORT . " instead");
			$discoveryPort = NetherNetServer::DISCOVERY_PORT;
		}
		if ($discoveryPort === $bindPort) {
			$logger->warning("The NetherNet discovery-port can't be the bind port, RakNet uses it. Players on the same network won't see the proxy in their list");
			$discoveryPort = 0;
		}

		$udpPort = $settings->getUdpPort();
		if ($udpPort < 0 || $udpPort > 65535) {
			$logger->warning("Invalid NetherNet udp-port $udpPort, every player gets a port of their own instead");
			$udpPort = 0;
		} elseif ($udpPort !== 0 && ($udpPort === $bindPort || $udpPort === $discoveryPort)) {
			$user = $udpPort === $bindPort ? "RakNet" : "LAN discovery";
			$logger->warning("The NetherNet udp-port $udpPort is already used by $user, every player gets a port of their own instead");
			$udpPort = 0;
		}

		$tlsCertificate = $settings->getTlsCertificate();
		$tlsKey = $settings->getTlsKey();
		$identityDomain = $settings->getIdentityDomain();

		return new self(
			$networkId,
			$bindAddress,
			$signallingPort !== 0 ? $signallingPort : $bindPort,
			$discoveryPort,
			$udpPort !== 0 ? $udpPort : null,
			self::parsePortRange($settings->getUdpPortRange(), $logger),
			$name,
			$subMotd,
			$maxPlayers,
			$xboxAuth,
			$settings->getRequireIdentity() ?? $xboxAuth,
			$settings->getIceServers(),
			$settings->getIceUsername(),
			$settings->getIcePassword(),
			$settings->isRelayOnly(),
			$settings->getInterfaces(),
			$settings->getAdvertiseAddresses(),
			Path::makeAbsolute($settings->getIdentityKey() !== '' ? $settings->getIdentityKey() : 'identity.key', $dataPath),
			$identityDomain !== '' ? $identityDomain : (string) preg_replace('/§./u', '', $motd),
			$tlsCertificate !== '' ? Path::makeAbsolute($tlsCertificate, $dataPath) : null,
			$tlsKey !== '' ? Path::makeAbsolute($tlsKey, $dataPath) : null,
			max(1, $settings->getMaxPendingNegotiations()),
			max(1, $settings->getMaxNegotiationsPerAddress()),
			max(1, $settings->getHandshakeTimeout()),
			$settings->isVerboseLogging()
		);
	}

	/**
	 * @return array{int, int}|null
	 */
	private static function parsePortRange(string $range, \Logger $logger) : ?array
	{
		if ($range === '') {
			return null;
		}
		if (preg_match('/^\s*(\d{1,5})\s*-\s*(\d{1,5})\s*$/', $range, $matches) === 1) {
			$begin = (int) $matches[1];
			$end = (int) $matches[2];
			if ($begin >= 1 && $begin <= $end && $end <= 65535) {
				return [$begin, $end];
			}
		}
		$logger->warning("Invalid NetherNet udp-port-range \"$range\", expected something like \"30000-30999\". Using any free port instead");

		return null;
	}

	public function getSignallingPort() : int
	{
		return $this->signallingPort;
	}

	public function make(\Logger $logger) : NetherNetServer
	{
		$credentials = $this->iceServers === [] ? null : new Credentials([new IceServer(
			$this->iceServers,
			$this->iceUsername !== '' ? $this->iceUsername : null,
			$this->icePassword !== '' ? $this->icePassword : null
		)]);

		$server = new NetherNetServer(
			$logger,
			$this->networkId,
			new ServerData(
				serverName: $this->name,
				protocol: ProtocolInfo::CURRENT_PROTOCOL,
				gameVersion: ProtocolInfo::MINECRAFT_VERSION_NETWORK,
				levelName: $this->subMotd,
				maxPlayerCount: $this->maxPlayers,
				acceptsOnlineAuth: $this->xboxAuth,
				acceptsSelfSignedAuth: !$this->xboxAuth
			),
			bindAddress: $this->bindAddress,
			port: $this->discoveryPort,
			requireIdentity: $this->requireIdentity,
			credentials: $credentials,
			endpointAddress: "$this->bindAddress:$this->signallingPort",
			identityKeyPath: $this->identityKeyPath,
			identityDomain: $this->identityDomain,
			relayOnly: $this->relayOnly,
			requireEndpointIdentity: $this->requireIdentity,
			iceInterfaces: $this->interfaces,
			advertisedAddresses: $this->advertiseAddresses,
			icePortRange: $this->udpPortRange,
			tlsCertificatePath: $this->tlsCertificatePath,
			tlsKeyPath: $this->tlsKeyPath,
			// self signed players sign their offer too, just not with a token from Microsoft
			endpointTokenTrust: $this->requireIdentity && $this->xboxAuth ? TokenTrust::MINECRAFT_AUTH : TokenTrust::ANY,
			verboseLogging: $this->verboseLogging
		);
		$server->setNegotiationLimits($this->maxPendingNegotiations, $this->maxNegotiationsPerAddress);
		$server->setHandshakeTimeout($this->handshakeTimeout);
		$server->setUdpPort($this->udpPort, true);

		return $server;
	}
}
