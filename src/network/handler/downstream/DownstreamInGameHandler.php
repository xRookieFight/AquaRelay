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

use aquarelay\command\AvailableCommandsBuilder;
use aquarelay\event\default\player\PlayerJoinEvent;
use pocketmine\network\mcpe\protocol\AddActorPacket;
use pocketmine\network\mcpe\protocol\AddItemActorPacket;
use pocketmine\network\mcpe\protocol\AddPaintingPacket;
use pocketmine\network\mcpe\protocol\AddPlayerPacket;
use pocketmine\network\mcpe\protocol\AvailableCommandsPacket;
use pocketmine\network\mcpe\protocol\BossEventPacket;
use pocketmine\network\mcpe\protocol\DisconnectPacket;
use pocketmine\network\mcpe\protocol\PlayerListPacket;
use pocketmine\network\mcpe\protocol\PlayStatusPacket;
use pocketmine\network\mcpe\protocol\RemoveActorPacket;
use pocketmine\network\mcpe\protocol\RemoveObjectivePacket;
use pocketmine\network\mcpe\protocol\RequestChunkRadiusPacket;
use pocketmine\network\mcpe\protocol\SetDisplayObjectivePacket;
use pocketmine\network\mcpe\protocol\SetLocalPlayerAsInitializedPacket;
use pocketmine\network\mcpe\protocol\StartGamePacket;
use pocketmine\network\mcpe\protocol\TransferPacket;

class DownstreamInGameHandler extends AbstractDownstreamPacketHandler
{
	private function sendPostTransferSpawnInitialized() : void
	{
		$player = $this->getPlayer();
		$rewriteData = $player->getRewriteData();
		$downstream = $this->connection ?? $player->getDownstream();

		if ($downstream === null || !$downstream->isConnected()) {
			return;
		}

		if ($rewriteData->postTransferSpawnInitialized) {
			return;
		}

		$rewriteData->postTransferSpawnInitialized = true;

		$downstream->sendGamePacket(SetLocalPlayerAsInitializedPacket::create($rewriteData->originalEntityId));

		$chunkRadiusPacket = new RequestChunkRadiusPacket();
		$chunkRadiusPacket->radius = 8;
		$chunkRadiusPacket->maxRadius = 8;

		$downstream->sendGamePacket($chunkRadiusPacket);
	}

	public function handleAvailableCommands(AvailableCommandsPacket $packet) : bool
	{
		$player = $this->getPlayer();
		$server = $player->getServer();

		if (!$server->getConfig()->getMiscSettings()->getCommandInjection()) {
			return false;
		}

		$this->getPlayer()->sendDataPacket(
			AvailableCommandsBuilder::inject($packet, $server->getCommandMap(), $player)
		);

		return true;
	}

	public function handleStartGame(StartGamePacket $packet) : bool
	{
		$player = $this->getPlayer();
		$player->setBackendRuntimeId($packet->actorRuntimeId);

		$rewriteData = $player->getRewriteData();
		$rewriteData->entityId = $packet->actorRuntimeId;
		$rewriteData->originalEntityId = $packet->actorRuntimeId;
		$rewriteData->uniqueEntityId = $packet->actorUniqueId;
		$rewriteData->originalUniqueEntityId = $packet->actorUniqueId;
		$rewriteData->dimension = $packet->levelSettings->spawnSettings->getDimension();

		return false;
	}

	public function handleAddPlayer(AddPlayerPacket $packet) : bool
	{
		$this->getPlayer()->addEntity($packet->abilities->getTargetActorUniqueId());

		return false;
	}

	public function handleAddActor(AddActorPacket $packet) : bool
	{
		$this->getPlayer()->addEntity($packet->actorUniqueId);

		return false;
	}

	public function handleAddItemActor(AddItemActorPacket $packet) : bool
	{
		$this->getPlayer()->addEntity($packet->actorUniqueId);

		return false;
	}

	public function handleAddPainting(AddPaintingPacket $packet) : bool
	{
		$this->getPlayer()->addEntity($packet->actorUniqueId);

		return false;
	}

	public function handleRemoveActor(RemoveActorPacket $packet) : bool
	{
		$this->getPlayer()->removeEntity($packet->actorUniqueId);

		return false;
	}

	public function handleBossEvent(BossEventPacket $packet) : bool
	{
		if ($packet->eventType === BossEventPacket::TYPE_SHOW) {
			$this->getPlayer()->addBossbar($packet->bossActorUniqueId);
		} elseif ($packet->eventType === BossEventPacket::TYPE_HIDE) {
			$this->getPlayer()->removeBossbar($packet->bossActorUniqueId);
		}

		return false;
	}

	public function handlePlayerList(PlayerListPacket $packet) : bool
	{
		$player = $this->getPlayer();
		foreach ($packet->getEntries() as $entry) {
			if ($entry->type === PlayerListPacket::TYPE_ADD) {
				$player->addPlayerToList($entry->uuid->toString());
			} else {
				$player->removePlayerFromList($entry->uuid->toString());
			}
		}

		return false;
	}

	public function handleSetDisplayObjective(SetDisplayObjectivePacket $packet) : bool
	{
		$this->getPlayer()->addObjective($packet->objectiveName);

		return false;
	}

	public function handleRemoveObjective(RemoveObjectivePacket $packet) : bool
	{
		$this->getPlayer()->removeObjective($packet->objectiveName);

		return false;
	}

	public function handlePlayStatus(PlayStatusPacket $packet) : bool
	{
		if ($packet->status === PlayStatusPacket::LOGIN_SUCCESS) {
			$this->getPlayer()->getNetworkSession()->getLogger()->debug('Suppressing duplicate LOGIN_SUCCESS from backend');

			return true;
		}

		if ($packet->status === PlayStatusPacket::PLAYER_SPAWN) {
			$player = $this->getPlayer();

			if ($player->hasJoined()) {
				$this->sendPostTransferSpawnInitialized();

				return false;
			}

			if ($player->backendRuntimeId === null) {
				$player->getNetworkSession()->getLogger()->debug('Cannot send spawn notification: backendRuntimeId is null.');
			} else {
				$player->getNetworkSession()->getLogger()->debug('Sending spawn notification, waiting for spawn response');
				$player->markJoined();

				$event = new PlayerJoinEvent($player);
				$event->call();
			}
		}

		return false;
	}

	public function handleTransfer(TransferPacket $packet) : bool
	{
		$serverManager = $this->getPlayer()->getServer()->getServerManager();
		$ipAddress = $packet->address;

		$server = $serverManager->get($ipAddress) ?? $serverManager->getByAddress($ipAddress, $packet->port);
		if ($server !== null) {
			$this->getPlayer()->transferToBackend($server);
		}

		return true;
	}

	public function handleDisconnect(DisconnectPacket $packet) : bool
	{
		if ($this->connection !== null) {
			$this->getPlayer()->onBackendDisconnectPacket($this->connection, $packet);
		} else {
			$this->getPlayer()->tryFallbackOrDisconnect();
		}

		return true;
	}
}
