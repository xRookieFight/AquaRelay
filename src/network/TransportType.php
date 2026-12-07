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

namespace aquarelay\network;

use pocketmine\network\mcpe\protocol\ProtocolInfo;
use function array_filter;
use function max;

enum TransportType : string
{
	case RAKNET = 'raknet';
	case NETHERNET = 'nethernet';

	/** The first protocol spoken over NetherNet, everything older is RakNet only. */
	public const NETHERNET_MIN_PROTOCOL = ProtocolInfo::PROTOCOL_1_26_50;

	public static function fromProtocol(int $protocolId) : self
	{
		return $protocolId >= self::NETHERNET_MIN_PROTOCOL ? self::NETHERNET : self::RAKNET;
	}

	public function supportsProtocol(int $protocolId) : bool
	{
		return self::fromProtocol($protocolId) === $this;
	}

	public function getLatestProtocol() : int
	{
		return max(array_filter(ProtocolInfo::ACCEPTED_PROTOCOL, $this->supportsProtocol(...)));
	}
}
