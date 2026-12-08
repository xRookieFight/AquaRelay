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

use aquarelay\event\default\player\PlayerChatEvent;
use pocketmine\network\mcpe\protocol\AnimatePacket;
use pocketmine\network\mcpe\protocol\ClientCacheStatusPacket;
use pocketmine\network\mcpe\protocol\CommandRequestPacket;
use pocketmine\network\mcpe\protocol\DataPacket;
use pocketmine\network\mcpe\protocol\InteractPacket;
use pocketmine\network\mcpe\protocol\MobEquipmentPacket;
use pocketmine\network\mcpe\protocol\ModalFormResponsePacket;
use pocketmine\network\mcpe\protocol\MovePlayerPacket;
use pocketmine\network\mcpe\protocol\PlayerActionPacket;
use pocketmine\network\mcpe\protocol\SetLocalPlayerAsInitializedPacket;
use pocketmine\network\mcpe\protocol\TextPacket;
use pocketmine\network\mcpe\protocol\types\PlayerAction;
use function array_shift;
use function count;
use function explode;
use function implode;
use function ltrim;
use function strtolower;
use function trim;

class UpstreamInGameHandler extends AbstractUpstreamPacketHandler
{
	private function rewriteClientRuntimeId(int $runtimeId) : int
	{
		$player = $this->session->getPlayer();

		if ($player === null) {
			return $runtimeId;
		}

		$rewriteData = $player->getRewriteData();
		$backendRuntimeId = $rewriteData->originalEntityId;
		$clientRuntimeId = $rewriteData->entityId;

		if ($clientRuntimeId !== 0 && $backendRuntimeId !== 0 && $runtimeId === $clientRuntimeId && $clientRuntimeId !== $backendRuntimeId) {
			return $backendRuntimeId;
		}

		return $runtimeId;
	}

	private function forwardIfRewritten(DataPacket $packet, int $original, int $rewritten) : bool
	{
		if ($rewritten !== $original) {
			$this->session->getPlayer()?->sendToBackend($packet);

			return true;
		}

		return false;
	}

	public function shouldForwardUnhandled() : bool
	{
		return true;
	}

	public function handleMovePlayer(MovePlayerPacket $packet) : bool
	{
		$original = $packet->actorRuntimeId;
		$packet->actorRuntimeId = $this->rewriteClientRuntimeId($original);

		return $this->forwardIfRewritten($packet, $original, $packet->actorRuntimeId);
	}

	public function handleAnimate(AnimatePacket $packet) : bool
	{
		$original = $packet->actorRuntimeId;
		$packet->actorRuntimeId = $this->rewriteClientRuntimeId($original);

		return $this->forwardIfRewritten($packet, $original, $packet->actorRuntimeId);
	}

	public function handleMobEquipment(MobEquipmentPacket $packet) : bool
	{
		$original = $packet->actorRuntimeId;
		$packet->actorRuntimeId = $this->rewriteClientRuntimeId($original);

		return $this->forwardIfRewritten($packet, $original, $packet->actorRuntimeId);
	}

	public function handleSetLocalPlayerAsInitialized(SetLocalPlayerAsInitializedPacket $packet) : bool
	{
		$original = $packet->actorRuntimeId;
		$packet->actorRuntimeId = $this->rewriteClientRuntimeId($original);

		return $this->forwardIfRewritten($packet, $original, $packet->actorRuntimeId);
	}

	public function handleInteract(InteractPacket $packet) : bool
	{
		$original = $packet->targetActorRuntimeId;
		$packet->targetActorRuntimeId = $this->rewriteClientRuntimeId($original);

		return $this->forwardIfRewritten($packet, $original, $packet->targetActorRuntimeId);
	}

	public function handleText(TextPacket $packet) : bool
	{
		$player = $this->session->getPlayer();
		if ($player === null) {
			return true;
		}

		$original = $packet->message;
		$event = new PlayerChatEvent($player, $packet->message);
		$event->call();

		if ($event->isCancelled()) {
			return true;
		}

		if ($event->getMessage() !== $original) {
			$packet->message = $event->getMessage();
			$player->sendToBackend($packet);

			return true;
		}

		return false;
	}

	public function handleCommandRequest(CommandRequestPacket $packet) : bool
	{
		$message = trim($packet->command);

		if ($message === "" || $message[0] !== "/") {
			return false;
		}

		$commandLine = ltrim($message, "/");

		if ($commandLine === "") {
			return false;
		}

		if ($this->session->getPlayer() !== null) {
			$player = $this->session->getPlayer();
			$commandMap = $player->getServer()->getCommandMap();

			$parts = explode(" ", $commandLine);
			$commandName = strtolower(array_shift($parts));
			$args = $parts;

			$command = $commandMap->getCommand($commandName);

			if ($command === null) {
				return false;
			}

			$commandMap->dispatch($player, $commandName . (count($args) > 0 ? " " : "") . implode(" ", $args));
		}

		return true;
	}

	public function handleModalFormResponse(ModalFormResponsePacket $packet) : bool
	{
		if ($this->session->getPlayer()->onFormSubmit($packet->formId, $packet->formData)) {
			return true;
		}

		return false;
	}

	public function handlePlayerAction(PlayerActionPacket $packet) : bool
	{
		if ($packet->action === PlayerAction::DIMENSION_CHANGE_ACK) {
			$rewriteData = $this->session->getPlayer()->getRewriteData();

			if ($rewriteData->transferCallback !== null) {
				return $rewriteData->transferCallback->onDimChangeSuccess();
			}
		}

		$original = $packet->actorRuntimeId;
		$packet->actorRuntimeId = $this->rewriteClientRuntimeId($original);

		return $this->forwardIfRewritten($packet, $original, $packet->actorRuntimeId);
	}

	public function handleClientCacheStatus(ClientCacheStatusPacket $packet) : bool
	{
		$this->session->getPlayer()?->setCacheStatusPacket($packet);

		return true;
	}
}
