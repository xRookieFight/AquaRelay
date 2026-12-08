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

namespace aquarelay\network\encryption;

use aquarelay\utils\JWTUtils;
use aquarelay\utils\LoginData;
use PHPUnit\Framework\TestCase;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use Ramsey\Uuid\Uuid;
use function json_decode;
use function json_encode;
use const JSON_THROW_ON_ERROR;

/**
 * @author xRookieFight
 * @since 1.0.2
 */
final class IdentityForwardingTest extends TestCase
{
	private const UUID = '7d3a1f3e-6c1b-4d0f-9a55-0c8f1f3f2a11';

	public function testSignsIdentityWithTheSecret() : void
	{
		$claims = $this->forward('secret', true);

		self::assertTrue($claims['AquaRelay_Authenticated']);
		self::assertSame(
			EncryptionUtils::signForwardedIdentity('secret', $claims['AquaRelay_Timestamp'], EncryptionUtils::getPublicKeyDerBase64(), self::UUID, '2535', true, '192.0.2.1', 'Steve'),
			$claims['AquaRelay_Signature']
		);
	}

	public function testDropsForwardingDataOfTheClient() : void
	{
		$claims = $this->forward('', false);

		self::assertFalse($claims['AquaRelay_Authenticated']);
		self::assertSame('192.0.2.1', $claims['AquaRelay_IP']);
		self::assertArrayNotHasKey('AquaRelay_Signature', $claims);
		self::assertSame('kept', $claims['DeviceModel']);
	}

	public function testSelfSignedTokenIncludesXidClaim() : void
	{
		$jwt = JWTUtils::b64UrlEncode('{"alg":"ES384"}') . '.' . JWTUtils::b64UrlEncode('{}') . '.AA';
		$loginData = new LoginData('Steve', Uuid::fromString(self::UUID), '', [], $jwt, ProtocolInfo::CURRENT_PROTOCOL, authenticated: false);

		$packet = EncryptionUtils::createSelfSignedLoginPacket($loginData, ProtocolInfo::CURRENT_PROTOCOL, '192.0.2.1');
		$authInfo = json_decode($packet->authInfoJson, true, 512, JSON_THROW_ON_ERROR);
		[, $tokenClaims] = JWTUtils::parse($authInfo['Token']);

		self::assertSame('', $tokenClaims['xid']);
		self::assertSame('Steve', $tokenClaims['xname']);
		self::assertSame(self::UUID, $tokenClaims['leguuid']);
	}

	/**
	 * @return mixed[]
	 */
	private function forward(string $secret, bool $authenticated) : array
	{
		$clientData = ['AquaRelay_Authenticated' => true, 'AquaRelay_IP' => '127.0.0.1', 'AquaRelay_Signature' => 'fake', 'DeviceModel' => 'kept'];
		$jwt = JWTUtils::b64UrlEncode('{"alg":"ES384"}') . '.' . JWTUtils::b64UrlEncode(json_encode($clientData, JSON_THROW_ON_ERROR)) . '.AA';
		$loginData = new LoginData('Steve', Uuid::fromString(self::UUID), $authenticated ? '2535' : '', [], $jwt, ProtocolInfo::CURRENT_PROTOCOL, authenticated: $authenticated);

		$packet = EncryptionUtils::createSelfSignedLoginPacket($loginData, ProtocolInfo::CURRENT_PROTOCOL, '192.0.2.1', $secret);
		[, $claims] = JWTUtils::parse($packet->clientDataJwt);

		return $claims;
	}
}
