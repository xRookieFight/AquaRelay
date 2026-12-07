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

namespace aquarelay\utils;

use function base64_decode;
use function base64_encode;
use function chr;
use function chunk_split;
use function count;
use function explode;
use function intdiv;
use function is_array;
use function json_decode;
use function json_last_error_msg;
use function ltrim;
use function openssl_pkey_get_details;
use function openssl_pkey_get_public;
use function openssl_verify;
use function ord;
use function pack;
use function rtrim;
use function str_repeat;
use function str_split;
use function strlen;
use function strtr;
use const OPENSSL_ALGO_SHA256;
use const OPENSSL_ALGO_SHA384;
use const OPENSSL_KEYTYPE_EC;
use const OPENSSL_KEYTYPE_RSA;

class JWTUtils
{
	private const ES384_SIGNATURE_LENGTH = 96;

	public static function b64UrlEncode(string $str) : string
	{
		return rtrim(strtr(base64_encode($str), '+/', '-_'), '=');
	}

	public static function b64UrlDecode(string $str) : string
	{
		if (0 !== ($len = strlen($str) % 4)) {
			$str .= str_repeat('=', 4 - $len);
		}
		$decoded = base64_decode(strtr($str, '-_', '+/'), true);
		if ($decoded === false) {
			throw new JWTException('Malformed base64url encoded payload could not be decoded');
		}

		return $decoded;
	}

	public static function parse(string $token) : array
	{
		$v = self::split($token);
		$header = json_decode(self::b64UrlDecode($v[0]), true);
		if (!is_array($header)) {
			throw new JWTException('Failed to decode JWT header JSON: ' . json_last_error_msg());
		}
		$body = json_decode(self::b64UrlDecode($v[1]), true);
		if (!is_array($body)) {
			throw new JWTException('Failed to decode JWT payload JSON: ' . json_last_error_msg());
		}
		$signature = self::b64UrlDecode($v[2]);

		return [$header, $body, $signature];
	}

	/**
	 * Checks a signature made by a client or another server.
	 *
	 * @param string $publicKey base64 encoded DER key on the P-384 curve
	 */
	public static function verifyEs384(string $token, string $publicKey) : bool
	{
		[$header, $body, $signature] = self::split($token);
		$raw = self::b64UrlDecode($signature);
		if (strlen($raw) !== self::ES384_SIGNATURE_LENGTH) {
			return false;
		}
		[$r, $s] = str_split($raw, intdiv(self::ES384_SIGNATURE_LENGTH, 2));

		return self::verify("$header.$body", self::encodeDer(0x30, self::encodeDerInteger($r) . self::encodeDerInteger($s)), $publicKey, OPENSSL_KEYTYPE_EC, OPENSSL_ALGO_SHA384);
	}

	/**
	 * Checks a signature made by the Minecraft authorization service.
	 *
	 * @param string $publicKey base64 encoded DER key
	 */
	public static function verifyRs256(string $token, string $publicKey) : bool
	{
		[$header, $body, $signature] = self::split($token);

		return self::verify("$header.$body", self::b64UrlDecode($signature), $publicKey, OPENSSL_KEYTYPE_RSA, OPENSSL_ALGO_SHA256);
	}

	/**
	 * Turns the modulus and exponent of a JSON Web Key into a base64 encoded DER key.
	 */
	public static function rsaKeyToDer(string $modulus, string $exponent) : string
	{
		$key = self::encodeDer(0x30, self::encodeDerInteger(self::b64UrlDecode($modulus)) . self::encodeDerInteger(self::b64UrlDecode($exponent)));
		$algorithm = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00"; // rsaEncryption

		return base64_encode(self::encodeDer(0x30, $algorithm . self::encodeDer(0x03, "\x00" . $key)));
	}

	private static function verify(string $input, string $signature, string $publicKey, int $keyType, int $algorithm) : bool
	{
		$key = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split($publicKey, 64, "\n") . "-----END PUBLIC KEY-----\n");
		if ($key === false) {
			throw new JWTException('Invalid public key');
		}
		if ((openssl_pkey_get_details($key)['type'] ?? null) !== $keyType) {
			throw new JWTException('Unexpected type of public key');
		}

		return openssl_verify($input, $signature, $key, $algorithm) === 1;
	}

	private static function encodeDerInteger(string $value) : string
	{
		$value = ltrim($value, "\x00");
		// a leading 1 bit would make the number negative
		if ($value === '' || ord($value[0]) >= 0x80) {
			$value = "\x00" . $value;
		}

		return self::encodeDer(0x02, $value);
	}

	private static function encodeDer(int $tag, string $data) : string
	{
		$length = strlen($data);
		if ($length < 0x80) {
			return chr($tag) . chr($length) . $data;
		}
		$lengthBytes = ltrim(pack('N', $length), "\x00");

		return chr($tag) . chr(0x80 | strlen($lengthBytes)) . $lengthBytes . $data;
	}

	private static function split(string $jwt) : array
	{
		$v = explode('.', $jwt, limit: 4);
		if (count($v) !== 3) {
			throw new JWTException('Expected exactly 3 JWT parts delimited by a period');
		}

		return [$v[0], $v[1], $v[2]];
	}
}
