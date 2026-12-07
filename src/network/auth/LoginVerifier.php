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

use aquarelay\utils\JWTException;
use aquarelay\utils\JWTUtils;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use function array_key_last;
use function chr;
use function count;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function md5;
use function ord;
use function rtrim;
use function time;

/**
 * Checks the signatures of a login. Every method also checks that the client data was signed with the key of the
 * player, because the skin and device info come from there.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class LoginVerifier
{
	public const AUDIENCE = 'api://auth-minecraft-services/multiplayer';

	/** Signs the certificate chains of clients older than 1.21.93. */
	private const MOJANG_ROOT_KEY = 'MHYwEAYHKoZIzj0CAQYFK4EEACIDYgAECRXueJeTDqNRRgJi/vlRufByu/2G0i2Ebt6YMar5QX/R0DIIyrJMcUpruK4QveTfJSTp3Shlq4Gk34cD/4GUWwkv0DVuzeuB+tXija7HBxii03NHDbPAD0AKnLr2wdAp';

	private const MAX_CHAIN_LENGTH = 3;
	private const MAX_CLOCK_DRIFT = 60;

	public function __construct(private readonly string $rootKey = self::MOJANG_ROOT_KEY) {}

	/**
	 * Returns the ID of the key that signed a token. The token is not verified at this point.
	 *
	 * @throws LoginVerificationException
	 */
	public function getKeyId(string $token) : string
	{
		[$header] = self::parse($token);
		if (($header['alg'] ?? null) !== 'RS256') {
			throw new LoginVerificationException('Unexpected token algorithm');
		}

		return self::getString($header, 'kid');
	}

	/**
	 * Verifies a token issued by the Minecraft authorization service.
	 *
	 * @param AuthKey|null $key null skips the signature, the player doesn't count as authenticated then
	 *
	 * @throws LoginVerificationException
	 */
	public function verifyIssuedToken(string $token, ?AuthKey $key, string $clientDataJwt) : VerifiedIdentity
	{
		[$header, $claims] = self::parse($token);

		if ($key !== null) {
			if (($header['alg'] ?? null) !== 'RS256' || !self::checkSignature(fn() => JWTUtils::verifyRs256($token, $key->publicKey))) {
				throw new LoginVerificationException('Invalid token signature');
			}
			if (rtrim(self::getString($claims, 'iss'), '/') !== rtrim($key->issuer, '/')) {
				throw new LoginVerificationException('Invalid token issuer');
			}
		}
		self::checkAudience($claims);
		self::checkTime($claims, true);

		$publicKey = self::getString($claims, 'cpk');
		$this->verifyClientData($clientDataJwt, $publicKey);

		$xuid = self::getString($claims, 'xid');

		return new VerifiedIdentity(self::getString($claims, 'xname'), self::uuidFromXuid($xuid), $key !== null ? $xuid : '', $publicKey, $key !== null);
	}

	/**
	 * Verifies a token the client signed on its own. It only proves that the client owns the key, the name is
	 * whatever the player typed in.
	 *
	 * @throws LoginVerificationException
	 */
	public function verifySelfSignedToken(string $token, string $clientDataJwt) : VerifiedIdentity
	{
		[$header, $claims] = self::parse($token);

		$publicKey = self::getString($claims, 'cpk');
		$this->verifySelfSigned($token, $header, $publicKey);
		self::checkAudience($claims);
		self::checkTime($claims);
		$clientData = $this->verifyClientData($clientDataJwt, $publicKey);

		$username = $claims['xname'] ?? '';
		if (!is_string($username) || $username === '') {
			$username = self::getString($clientData, 'ThirdPartyName');
		}

		return new VerifiedIdentity($username, self::parseUuid(self::getString($claims, 'leguuid')), '', $publicKey, false);
	}

	/**
	 * Verifies the certificate chain older clients send. The player is authenticated if the root key of Mojang is
	 * part of the chain.
	 *
	 * @param mixed[] $chain
	 *
	 * @throws LoginVerificationException
	 */
	public function verifyChain(array $chain, string $clientDataJwt) : VerifiedIdentity
	{
		if ($chain === [] || count($chain) > self::MAX_CHAIN_LENGTH) {
			throw new LoginVerificationException('Unexpected length of the certificate chain');
		}

		$authenticated = false;
		$expectedKey = null;
		$identity = null;
		$last = array_key_last($chain);

		foreach ($chain as $index => $token) {
			if (!is_string($token)) {
				throw new LoginVerificationException('Expected the certificate chain to contain strings');
			}
			[$header, $claims] = self::parse($token);
			$this->verifySelfSigned($token, $header, $expectedKey);
			self::checkTime($claims);

			if ($expectedKey === $this->rootKey) {
				$authenticated = true;
			}
			$expectedKey = self::getString($claims, 'identityPublicKey');

			// anybody can put their own links around a real chain, so only the end of it may name the player
			if (isset($claims['extraData']) !== ($index === $last)) {
				throw new LoginVerificationException('Expected the identity in the last link of the certificate chain');
			}
			$identity = $claims['extraData'] ?? null;
		}

		if (!is_array($identity)) {
			throw new LoginVerificationException('The certificate chain has no identity');
		}
		$this->verifyClientData($clientDataJwt, $expectedKey);

		return new VerifiedIdentity(
			self::getString($identity, 'displayName'),
			self::parseUuid(self::getString($identity, 'identity')),
			$authenticated ? self::getString($identity, 'XUID') : '',
			$expectedKey,
			$authenticated
		);
	}

	/**
	 * @return mixed[] claims of the client data
	 * @throws LoginVerificationException
	 */
	private function verifyClientData(string $token, string $publicKey) : array
	{
		[$header, $claims] = self::parse($token);
		$this->verifySelfSigned($token, $header, $publicKey);

		return $claims;
	}

	/**
	 * @param mixed[]     $header
	 * @param string|null $expectedKey null trusts the key in the header, which is only fine for the start of a chain
	 *
	 * @throws LoginVerificationException
	 */
	private function verifySelfSigned(string $token, array $header, ?string $expectedKey) : void
	{
		$key = $expectedKey ?? self::getString($header, 'x5u');
		if (($header['alg'] ?? null) !== 'ES384' || !self::checkSignature(fn() => JWTUtils::verifyEs384($token, $key))) {
			throw new LoginVerificationException('Invalid signature');
		}
	}

	/**
	 * @param \Closure() : bool $check
	 * @throws LoginVerificationException
	 */
	private static function checkSignature(\Closure $check) : bool
	{
		try {
			return $check();
		} catch (JWTException $e) {
			throw new LoginVerificationException($e->getMessage(), 0, $e);
		}
	}

	/**
	 * @param mixed[] $claims
	 * @throws LoginVerificationException
	 */
	private static function checkAudience(array $claims) : void
	{
		$audience = $claims['aud'] ?? null;
		// it may be a single string or a list of them
		if ($audience !== self::AUDIENCE && !(is_array($audience) && in_array(self::AUDIENCE, $audience, true))) {
			throw new LoginVerificationException('Invalid token audience');
		}
	}

	/**
	 * @param mixed[] $claims
	 * @throws LoginVerificationException
	 */
	private static function checkTime(array $claims, bool $requireExpiry = false) : void
	{
		$now = time();
		$notBefore = $claims['nbf'] ?? null;
		if ($notBefore !== null && (!is_int($notBefore) || $notBefore > $now + self::MAX_CLOCK_DRIFT)) {
			throw new LoginVerificationException('The token is not valid yet');
		}
		$expiry = $claims['exp'] ?? null;
		if ($expiry === null ? $requireExpiry : (!is_int($expiry) || $expiry < $now - self::MAX_CLOCK_DRIFT)) {
			throw new LoginVerificationException('The token is expired');
		}
	}

	/**
	 * @return array{mixed[], mixed[]}
	 * @throws LoginVerificationException
	 */
	private static function parse(string $token) : array
	{
		try {
			[$header, $claims] = JWTUtils::parse($token);
		} catch (JWTException $e) {
			throw new LoginVerificationException($e->getMessage(), 0, $e);
		}

		return [$header, $claims];
	}

	/**
	 * @param mixed[] $data
	 * @throws LoginVerificationException
	 */
	private static function getString(array $data, string $name) : string
	{
		$value = $data[$name] ?? null;
		if (!is_string($value) || $value === '') {
			throw new LoginVerificationException("Missing \"$name\" in the login");
		}

		return $value;
	}

	/**
	 * @throws LoginVerificationException
	 */
	private static function parseUuid(string $uuid) : UuidInterface
	{
		if (!Uuid::isValid($uuid)) {
			throw new LoginVerificationException('Invalid UUID');
		}

		return Uuid::fromString($uuid);
	}

	private static function uuidFromXuid(string $xuid) : UuidInterface
	{
		$hash = md5('pocket-auth-1-xuid:' . $xuid, true);
		$hash[6] = chr((ord($hash[6]) & 0x0F) | 0x30);
		$hash[8] = chr((ord($hash[8]) & 0x3F) | 0x80);

		return Uuid::fromBytes($hash);
	}
}
