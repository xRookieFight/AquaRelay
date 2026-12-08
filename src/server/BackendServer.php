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

namespace aquarelay\server;

use aquarelay\network\TransportType;
use function fclose;
use function filter_var;
use function fsockopen;
use function gethostbyname;
use function in_array;
use function max;
use function microtime;
use function min;
use function ord;
use function pack;
use function random_int;
use function socket_close;
use function socket_connect;
use function socket_create;
use function socket_last_error;
use function socket_recv;
use function socket_select;
use function socket_send;
use function socket_set_nonblock;
use function str_contains;
use function strlen;
use function substr;
use function trim;
use const AF_INET;
use const AF_INET6;
use const FILTER_FLAG_IPV4;
use const FILTER_FLAG_IPV6;
use const FILTER_VALIDATE_IP;
use const PHP_INT_MAX;
use const SOCK_DGRAM;
use const SOCKET_EAGAIN;
use const SOCKET_ECONNREFUSED;
use const SOCKET_EWOULDBLOCK;
use const SOL_UDP;

final readonly class BackendServer
{
	private const RAKNET_UNCONNECTED_PING = 0x01;
	private const RAKNET_UNCONNECTED_PONG = 0x1c;
	private const RAKNET_MAGIC = "\x00\xff\xff\x00\xfe\xfe\xfe\xfe\xfd\xfd\xfd\xfd\x12\x34\x56\x78";
	private const UDP_PING_RETRY_INTERVAL = 0.5;

	public function __construct(
		private string $name,
		private string $address,
		private int    $port,
		private int    $priority,
		private ?TransportType $transport = null,
		private int    $weight = 1
	) {}

	public static function create(string $name, string $address, int $port, int $priority, ?TransportType $transport = null, int $weight = 1) : BackendServer
	{
		return new self(
			$name,
			$address,
			$port,
			$priority,
			$transport,
			$weight
		);
	}

	public function getName() : string { return $this->name; }
	public function getAddress() : string { return $this->address; }
	public function getPort() : int { return $this->port; }
	public function getPriority() : int { return $this->priority; }
	/** Returns null if it depends on the version of the player. */
	public function getTransport() : ?TransportType { return $this->transport; }
	public function getWeight() : int { return $this->weight; }

	/**
	 * Probes whether the backend responds on its configured transport. Blocking; intended for plugins and async use,
	 * not the main proxy tick.
	 */
	public function isOnline(int $timeout = 5) : bool
	{
		$seconds = max(1, $timeout);

		if ($this->transport === TransportType::NETHERNET) {
			return $this->probeTcp((float) $seconds);
		}

		$start = microtime(true);
		if ($this->transport === TransportType::RAKNET) {
			return $this->probeRakNet($start + $seconds);
		}

		// a firewall can swallow the ping, so half of the time is left for NetherNet
		return $this->probeRakNet($start + $seconds / 2) || $this->probeTcp($start + $seconds - microtime(true));
	}

	private function probeRakNet(float $deadline) : bool
	{
		$host = trim($this->address, '[]');
		$isIpv6 = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
		if (!$isIpv6 && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
			$resolved = gethostbyname($host);
			if ($resolved === $host) {
				return false;
			}
			$host = $resolved;
		}

		$socket = @socket_create($isIpv6 ? AF_INET6 : AF_INET, SOCK_DGRAM, SOL_UDP);
		if ($socket === false) {
			return false;
		}

		try {
			socket_set_nonblock($socket);
			if (!@socket_connect($socket, $host, $this->port)) {
				return false;
			}

			$ping = pack('CJ', self::RAKNET_UNCONNECTED_PING, (int) (microtime(true) * 1000))
				. self::RAKNET_MAGIC
				. pack('J', random_int(1, PHP_INT_MAX));

			$nextSend = 0.0;
			while (($now = microtime(true)) < $deadline) {
				if ($now >= $nextSend) {
					if (@socket_send($socket, $ping, strlen($ping), 0) === false) {
						$err = socket_last_error($socket);
						if ($err === SOCKET_ECONNREFUSED) {
							return false;
						}
					}
					$nextSend = $now + self::UDP_PING_RETRY_INTERVAL;
				}

				$wait = min($deadline - $now, max(0.01, $nextSend - $now));
				$sec = (int) $wait;
				$usec = (int) (($wait - $sec) * 1_000_000);
				$read = [$socket];
				$write = $except = null;
				$ready = @socket_select($read, $write, $except, $sec, $usec);
				if ($ready === false) {
					return false;
				}
				if ($ready === 0) {
					continue;
				}

				$buffer = '';
				$bytes = @socket_recv($socket, $buffer, 4096, 0);
				if ($bytes === false) {
					$err = socket_last_error($socket);
					if (in_array($err, [SOCKET_EAGAIN, SOCKET_EWOULDBLOCK], true)) {
						continue;
					}

					return false;
				}

				if ($bytes >= 33 && ord($buffer[0]) === self::RAKNET_UNCONNECTED_PONG && substr($buffer, 17, 16) === self::RAKNET_MAGIC) {
					return true;
				}
			}

			return false;
		} finally {
			@socket_close($socket);
		}
	}

	private function probeTcp(float $timeout) : bool
	{
		$host = trim($this->address, '[]');
		if (str_contains($host, ':')) {
			$host = "[$host]";
		}

		$errno = 0;
		$errstr = '';
		$socket = @fsockopen($host, $this->port, $errno, $errstr, $timeout);
		if ($socket === false) {
			return false;
		}

		fclose($socket);

		return true;
	}
}
