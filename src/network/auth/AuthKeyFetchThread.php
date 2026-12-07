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

namespace aquarelay\network\auth;

use pmmp\thread\Thread;
use pocketmine\snooze\SleeperHandlerEntry;
use function dirname;
use function error_get_last;
use function file_get_contents;
use function ini_get;
use function is_array;
use function is_file;
use function is_string;
use function json_decode;
use function openssl_get_cert_locations;
use function str_starts_with;
use function stream_context_create;
use const PHP_OS_FAMILY;

/**
 * Downloads the current signing keys of the Minecraft authorization service once, then ends.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class AuthKeyFetchThread extends Thread
{
	private const CONFIGURATION_URL = 'https://authorization.franchise.minecraft-services.net/.well-known/openid-configuration';
	private const TIMEOUT_SECONDS = 10;

	/** Static PHP builds don't know where the system keeps its certificates. */
	private const CA_FILES = [
		'/etc/ssl/certs/ca-certificates.crt',
		'/etc/pki/tls/certs/ca-bundle.crt',
		'/etc/ssl/cert.pem',
		'/etc/ssl/ca-bundle.pem',
	];

	private ?string $issuer = null;
	private ?string $keys = null;
	private ?string $error = null;
	private bool $finished = false;

	public function __construct(private SleeperHandlerEntry $sleeperEntry) {}

	public function isFinished() : bool
	{
		return $this->finished;
	}

	public function getIssuer() : ?string
	{
		return $this->issuer;
	}

	/**
	 * Returns the raw JSON Web Key Set, or null if the download failed.
	 */
	public function getKeys() : ?string
	{
		return $this->keys;
	}

	public function getError() : ?string
	{
		return $this->error;
	}

	public function run() : void
	{
		require dirname(__DIR__, 3) . '/vendor/autoload.php';

		try {
			$configuration = json_decode(self::fetch(self::CONFIGURATION_URL), true);
			$issuer = is_array($configuration) ? $configuration['issuer'] ?? null : null;
			$keysUrl = is_array($configuration) ? $configuration['jwks_uri'] ?? null : null;
			if (!is_string($issuer) || !is_string($keysUrl) || !str_starts_with($keysUrl, 'https://')) {
				throw new \RuntimeException('Unexpected response from the authorization service');
			}
			$keys = self::fetch($keysUrl);
			$this->issuer = $issuer;
			$this->keys = $keys;
		} catch (\Throwable $e) {
			$this->error = $e->getMessage();
		} finally {
			$this->finished = true;
			$this->sleeperEntry->createNotifier()->wakeupSleeper();
		}
	}

	private static function fetch(string $url) : string
	{
		$ssl = ['verify_peer' => true, 'verify_peer_name' => true];
		$caFile = self::findCaFile();
		if ($caFile !== null) {
			$ssl['cafile'] = $caFile;
		}

		$body = @file_get_contents($url, false, stream_context_create([
			'http' => ['timeout' => self::TIMEOUT_SECONDS],
			'ssl' => $ssl,
		]));
		if ($body === false) {
			throw new \RuntimeException(error_get_last()['message'] ?? "Failed to download $url");
		}

		return $body;
	}

	private static function findCaFile() : ?string
	{
		// Windows has its own certificate store and PHP uses it
		if (PHP_OS_FAMILY === 'Windows' || (string) ini_get('openssl.cafile') !== '' || is_file(openssl_get_cert_locations()['default_cert_file'])) {
			return null;
		}
		foreach (self::CA_FILES as $file) {
			if (is_file($file)) {
				return $file;
			}
		}

		return null;
	}
}
