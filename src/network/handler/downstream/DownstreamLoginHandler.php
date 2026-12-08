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

namespace aquarelay\network\handler\downstream;

use aquarelay\network\backend\BackendConnection;
use aquarelay\player\Player;
use aquarelay\utils\MainLogger;
use pocketmine\network\mcpe\protocol\DisconnectPacket;
use pocketmine\network\mcpe\protocol\PlayStatusPacket;
use pocketmine\network\mcpe\protocol\ResourcePackClientResponsePacket;
use pocketmine\network\mcpe\protocol\ResourcePacksInfoPacket;
use pocketmine\network\mcpe\protocol\ResourcePackStackPacket;
use pocketmine\network\mcpe\protocol\StartGamePacket;

/**
 * Handles the backend login and resource pack handshake until StartGame arrives, for both initial joins and switches.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
class DownstreamLoginHandler extends AbstractDownstreamPacketHandler
{
	public function __construct(
		Player $player,
		MainLogger $logger,
		private readonly BackendConnection $backendConnection
	) {
		parent::__construct($player, $logger, $backendConnection);
	}

	public function shouldForwardUnhandled() : bool
	{
		return false;
	}

	public function handlePlayStatus(PlayStatusPacket $packet) : bool
	{
		if ($packet->status === PlayStatusPacket::LOGIN_SUCCESS) {
			$cacheStatus = $this->player->getCacheStatusPacket();
			if ($cacheStatus !== null) {
				$this->backendConnection->sendGamePacket($cacheStatus);
			}

			return true;
		}

		if ($packet->status !== PlayStatusPacket::PLAYER_SPAWN) {
			$this->player->onBackendLoginRejected($this->backendConnection, $packet->status);
		}

		return true;
	}

	public function handleResourcePacksInfo(ResourcePacksInfoPacket $packet) : bool
	{
		$this->backendConnection->sendGamePacket(ResourcePackClientResponsePacket::create(
			ResourcePackClientResponsePacket::STATUS_HAVE_ALL_PACKS,
			[]
		));

		return true;
	}

	public function handleResourcePackStack(ResourcePackStackPacket $packet) : bool
	{
		$this->backendConnection->sendGamePacket(ResourcePackClientResponsePacket::create(
			ResourcePackClientResponsePacket::STATUS_COMPLETED,
			[]
		));

		return true;
	}

	public function handleStartGame(StartGamePacket $packet) : bool
	{
		$player = $this->getPlayer();
		$rewriteData = $player->getRewriteData();

		$player->activateConnection($this->backendConnection);

		if ($rewriteData->entityId === 0) {
			$player->setBackendRuntimeId($packet->actorRuntimeId);
			$rewriteData->entityId = $packet->actorRuntimeId;
			$rewriteData->originalEntityId = $packet->actorRuntimeId;
			$rewriteData->uniqueEntityId = $packet->actorUniqueId;
			$rewriteData->originalUniqueEntityId = $packet->actorUniqueId;
			$rewriteData->dimension = $packet->levelSettings->spawnSettings->getDimension();

			$this->backendConnection->setHandler(new DownstreamInGameHandler($player, $this->logger, $this->backendConnection));

			return false;
		}

		$switchHandler = new SwitchDownstreamHandler($player, $this->logger, $this->backendConnection);
		$this->backendConnection->setHandler($switchHandler);

		return $switchHandler->handleStartGame($packet);
	}

	public function handleDisconnect(DisconnectPacket $packet) : bool
	{
		$this->player->onBackendDisconnectPacket($this->backendConnection, $packet);

		return true;
	}
}
