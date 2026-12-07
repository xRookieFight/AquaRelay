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

use PHPUnit\Framework\TestCase;

/**
 * @author xRookieFight
 * @since 1.0.2
 */
final class JWTUtilsTest extends TestCase
{
	public function testBase64UrlRoundTrip() : void
	{
		$raw = "\x00\xff\xfe binary?>";

		self::assertSame($raw, JWTUtils::b64UrlDecode(JWTUtils::b64UrlEncode($raw)));
	}

	public function testParseRejectsWrongPartCount() : void
	{
		$this->expectException(JWTException::class);
		JWTUtils::parse('a.b');
	}
}
