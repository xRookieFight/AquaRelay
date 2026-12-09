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

namespace aquarelay\network\handler\upstream;

use aquarelay\network\TransportType;
use pocketmine\network\mcpe\protocol\NetworkSettingsPacket;
use pocketmine\network\mcpe\protocol\PlayStatusPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\RequestNetworkSettingsPacket;
use pocketmine\network\mcpe\protocol\types\CompressionAlgorithm;
use pocketmine\network\mcpe\protocol\types\SCTPRecoveryProfile;
use function in_array;

class UpstreamPreLoginHandler extends AbstractUpstreamPacketHandler
{
	public function handleRequestNetworkSettings(RequestNetworkSettingsPacket $packet) : bool
	{
		$protocolVersion = $packet->getProtocolVersion();
		if (!$this->isCompatibleProtocol($protocolVersion)) {
			$this->session->rejectLogin(PlayStatusPacket::LOGIN_FAILED_SERVER, "Unsupported protocol $protocolVersion");
			return true;
		}

		$transport = $this->session->getTransportType();
		if (!$transport->supportsProtocol($protocolVersion)) {
			$this->session->rejectLogin(
				$this->session->isNetherNet() ? PlayStatusPacket::LOGIN_FAILED_CLIENT : PlayStatusPacket::LOGIN_FAILED_SERVER,
				"Protocol $protocolVersion has to use " . TransportType::fromProtocol($protocolVersion)->value . ", but connected over $transport->value"
			);
			return true;
		}

		$this->session->setProtocolId($packet->getProtocolVersion());

		$pk = NetworkSettingsPacket::create(
			NetworkSettingsPacket::COMPRESS_EVERYTHING,
			CompressionAlgorithm::ZLIB,
			false,
			0,
			0,
			SCTPRecoveryProfile::CONSERVATIVE
		);
		$this->session->sendDataPacket($pk, true);
		$this->session->enableCompression();

		$this->session->onNetworkSettingsSuccess();

		return true;
	}

	protected function isCompatibleProtocol(int $protocolVersion) : bool
	{
		return in_array($protocolVersion, ProtocolInfo::ACCEPTED_PROTOCOL, true);
	}
}
