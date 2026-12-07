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

use aquarelay\utils\JWTUtils;
use PHPUnit\Framework\TestCase;
use function array_keys;
use function explode;
use function json_encode;
use function openssl_pkey_get_details;
use function openssl_pkey_new;
use function openssl_sign;
use function ord;
use function preg_replace;
use function str_pad;
use function substr;
use function time;
use const JSON_THROW_ON_ERROR;
use const OPENSSL_ALGO_SHA256;
use const OPENSSL_ALGO_SHA384;
use const OPENSSL_KEYTYPE_EC;
use const OPENSSL_KEYTYPE_RSA;
use const STR_PAD_LEFT;

/**
 * @author xRookieFight
 * @since 1.0.2
 */
final class LoginVerifierTest extends TestCase
{
	private const UUID = '7d3a1f3e-6c1b-4d0f-9a55-0c8f1f3f2a11';
	private const ISSUER = 'https://issuer.example/';

	private static \OpenSSLAsymmetricKey $rsa;
	private static \OpenSSLAsymmetricKey $client;
	private static \OpenSSLAsymmetricKey $root;
	private static \OpenSSLAsymmetricKey $other;

	public static function setUpBeforeClass() : void
	{
		self::$rsa = self::newKey(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
		self::$client = self::newKey(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1']);
		self::$root = self::newKey(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1']);
		self::$other = self::newKey(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1']);
	}

	public function testAcceptsIssuedToken() : void
	{
		$identity = $this->verifyIssued(self::issue(self::issuedClaims()));

		self::assertTrue($identity->authenticated);
		self::assertSame('Steve', $identity->username);
		self::assertSame('2535', $identity->xuid);
		self::assertSame(self::publicKey(self::$client), $identity->publicKey);
	}

	public function testRejectsChangedIssuedToken() : void
	{
		[$header, , $signature] = explode('.', self::issue(self::issuedClaims()));
		$body = JWTUtils::b64UrlEncode(json_encode(['xname' => 'Admin'] + self::issuedClaims(), JSON_THROW_ON_ERROR));

		$this->expectExceptionObject(new LoginVerificationException('Invalid token signature'));
		$this->verifyIssued("$header.$body.$signature");
	}

	public function testRejectsIssuedTokenSignedByThePlayer() : void
	{
		$this->expectExceptionObject(new LoginVerificationException('Invalid token signature'));
		$this->verifyIssued(self::sign(self::$client, self::issuedClaims()));
	}

	public function testRejectsExpiredIssuedToken() : void
	{
		$this->expectExceptionObject(new LoginVerificationException('The token is expired'));
		$this->verifyIssued(self::issue(['exp' => time() - 3600] + self::issuedClaims()));
	}

	public function testRejectsTokenOfAnotherService() : void
	{
		$this->expectExceptionObject(new LoginVerificationException('Invalid token audience'));
		$this->verifyIssued(self::issue(['aud' => 'api://something-else'] + self::issuedClaims()));
	}

	public function testRejectsIssuedTokenWithClientDataOfSomebodyElse() : void
	{
		$this->expectExceptionObject(new LoginVerificationException('Invalid signature'));
		$this->verifyIssued(self::issue(self::issuedClaims()), self::sign(self::$other, []));
	}

	public function testIssuedTokenWithoutKeyIsNotAuthenticated() : void
	{
		$identity = (new LoginVerifier())->verifyIssuedToken(self::issue(self::issuedClaims()), null, self::sign(self::$client, []));

		self::assertFalse($identity->authenticated);
		self::assertSame('', $identity->xuid);
	}

	public function testSelfSignedTokenFallsBackToThirdPartyName() : void
	{
		$claims = ['cpk' => self::publicKey(self::$client), 'aud' => LoginVerifier::AUDIENCE, 'leguuid' => self::UUID, 'xname' => ''];
		$identity = (new LoginVerifier())->verifySelfSignedToken(self::sign(self::$client, $claims), self::sign(self::$client, ['ThirdPartyName' => 'Alex']));

		self::assertFalse($identity->authenticated);
		self::assertSame('Alex', $identity->username);
		self::assertSame(self::UUID, $identity->uuid->toString());
	}

	public function testRejectsSelfSignedTokenOfAnotherKey() : void
	{
		$claims = ['cpk' => self::publicKey(self::$client), 'aud' => LoginVerifier::AUDIENCE, 'leguuid' => self::UUID, 'xname' => 'Alex'];

		$this->expectExceptionObject(new LoginVerificationException('Invalid signature'));
		(new LoginVerifier())->verifySelfSignedToken(self::sign(self::$other, $claims), self::sign(self::$client, []));
	}

	public function testChainWithRootKeyIsAuthenticated() : void
	{
		$identity = $this->verifyChain([
			self::sign(self::$client, ['identityPublicKey' => self::publicKey(self::$root)]),
			self::sign(self::$root, ['identityPublicKey' => self::publicKey(self::$other)]),
			self::sign(self::$other, self::identityClaims()),
		]);

		self::assertTrue($identity->authenticated);
		self::assertSame('2535', $identity->xuid);
	}

	public function testChainWithoutRootKeyHasNoXuid() : void
	{
		$identity = $this->verifyChain([self::sign(self::$client, self::identityClaims())]);

		self::assertFalse($identity->authenticated);
		self::assertSame('', $identity->xuid);
		self::assertSame('Steve', $identity->username);
	}

	public function testRejectsChainThatOnlyClaimsToHaveTheRootKey() : void
	{
		$this->expectExceptionObject(new LoginVerificationException('Invalid signature'));
		$this->verifyChain([
			self::sign(self::$client, ['identityPublicKey' => self::publicKey(self::$root)]),
			self::sign(self::$client, self::identityClaims()),
		]);
	}

	public function testRejectsIdentityBeforeTheEndOfTheChain() : void
	{
		$this->expectExceptionObject(new LoginVerificationException('Expected the identity in the last link of the certificate chain'));
		$this->verifyChain([
			self::sign(self::$client, self::identityClaims()),
			self::sign(self::$client, ['identityPublicKey' => self::publicKey(self::$client)]),
		]);
	}

	public function testParsesKeySet() : void
	{
		$details = openssl_pkey_get_details(self::$rsa);
		self::assertIsArray($details);
		$key = ['kid' => 'one', 'kty' => 'RSA', 'use' => 'sig', 'n' => JWTUtils::b64UrlEncode($details['rsa']['n']), 'e' => JWTUtils::b64UrlEncode($details['rsa']['e'])];

		$keys = AuthKeyStore::parseKeys(self::ISSUER, json_encode(['keys' => [$key, ['kid' => 'two', 'kty' => 'EC'], 'garbage']], JSON_THROW_ON_ERROR));

		self::assertSame(['one'], array_keys($keys));
		self::assertSame(self::publicKey(self::$rsa), $keys['one']->publicKey);
	}

	private function verifyIssued(string $token, ?string $clientData = null) : VerifiedIdentity
	{
		return (new LoginVerifier())->verifyIssuedToken($token, new AuthKey(self::ISSUER, self::publicKey(self::$rsa)), $clientData ?? self::sign(self::$client, []));
	}

	/**
	 * @param string[] $chain
	 */
	private function verifyChain(array $chain) : VerifiedIdentity
	{
		return (new LoginVerifier(self::publicKey(self::$root)))->verifyChain($chain, self::sign(self::$client, []));
	}

	/**
	 * @return mixed[]
	 */
	private static function issuedClaims() : array
	{
		return [
			'iss' => 'https://issuer.example',
			'aud' => LoginVerifier::AUDIENCE,
			'exp' => time() + 600,
			'cpk' => self::publicKey(self::$client),
			'xid' => '2535',
			'xname' => 'Steve',
		];
	}

	/**
	 * @return mixed[]
	 */
	private static function identityClaims() : array
	{
		return [
			'identityPublicKey' => self::publicKey(self::$client),
			'extraData' => ['XUID' => '2535', 'identity' => self::UUID, 'displayName' => 'Steve'],
		];
	}

	/**
	 * @param mixed[] $options
	 */
	private static function newKey(array $options) : \OpenSSLAsymmetricKey
	{
		$key = openssl_pkey_new($options + ['config' => __DIR__ . '/openssl.cnf']);
		self::assertNotFalse($key);

		return $key;
	}

	private static function publicKey(\OpenSSLAsymmetricKey $key) : string
	{
		$details = openssl_pkey_get_details($key);
		self::assertIsArray($details);

		return (string) preg_replace('/-----[^-]+-----|\s/', '', $details['key']);
	}

	/**
	 * @param mixed[] $claims
	 */
	private static function issue(array $claims) : string
	{
		$input = self::encode(['alg' => 'RS256', 'kid' => 'one'], $claims);
		openssl_sign($input, $signature, self::$rsa, OPENSSL_ALGO_SHA256);

		return $input . '.' . JWTUtils::b64UrlEncode($signature);
	}

	/**
	 * @param mixed[] $claims
	 */
	private static function sign(\OpenSSLAsymmetricKey $key, array $claims) : string
	{
		$input = self::encode(['alg' => 'ES384', 'x5u' => self::publicKey($key)], $claims);
		openssl_sign($input, $der, $key, OPENSSL_ALGO_SHA384);

		// SEQUENCE { INTEGER r, INTEGER s }
		$rLength = ord($der[3]);
		$r = substr($der, 4, $rLength);
		$s = substr($der, 4 + $rLength + 2);
		$raw = '';
		foreach ([$r, $s] as $value) {
			$raw .= substr(str_pad($value, 48, "\x00", STR_PAD_LEFT), -48);
		}

		return $input . '.' . JWTUtils::b64UrlEncode($raw);
	}

	/**
	 * @param mixed[] $header
	 * @param mixed[] $claims
	 */
	private static function encode(array $header, array $claims) : string
	{
		return JWTUtils::b64UrlEncode(json_encode($header, JSON_THROW_ON_ERROR)) . '.' . JWTUtils::b64UrlEncode(json_encode($claims, JSON_THROW_ON_ERROR));
	}
}
