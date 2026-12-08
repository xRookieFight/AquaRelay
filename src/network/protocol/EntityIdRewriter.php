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

namespace aquarelay\network\protocol;

use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\DataDecodeException;
use pmmp\encoding\VarInt;
use pocketmine\network\mcpe\protocol\ActorEventPacket;
use pocketmine\network\mcpe\protocol\ActorPickRequestPacket;
use pocketmine\network\mcpe\protocol\AddActorPacket;
use pocketmine\network\mcpe\protocol\AddItemActorPacket;
use pocketmine\network\mcpe\protocol\AddPaintingPacket;
use pocketmine\network\mcpe\protocol\AddPlayerPacket;
use pocketmine\network\mcpe\protocol\AgentAnimationPacket;
use pocketmine\network\mcpe\protocol\AnimateEntityPacket;
use pocketmine\network\mcpe\protocol\AnimatePacket;
use pocketmine\network\mcpe\protocol\BossEventPacket;
use pocketmine\network\mcpe\protocol\CameraInstructionPacket;
use pocketmine\network\mcpe\protocol\CameraPacket;
use pocketmine\network\mcpe\protocol\ChangeMobPropertyPacket;
use pocketmine\network\mcpe\protocol\ClientboundMapItemDataPacket;
use pocketmine\network\mcpe\protocol\ClientboundStonecutterSetRecipePacket;
use pocketmine\network\mcpe\protocol\ClientMovementPredictionSyncPacket;
use pocketmine\network\mcpe\protocol\CommandBlockUpdatePacket;
use pocketmine\network\mcpe\protocol\CommandOutputPacket;
use pocketmine\network\mcpe\protocol\CommandRequestPacket;
use pocketmine\network\mcpe\protocol\ContainerOpenPacket;
use pocketmine\network\mcpe\protocol\CreatePhotoPacket;
use pocketmine\network\mcpe\protocol\DataPacket;
use pocketmine\network\mcpe\protocol\DebugInfoPacket;
use pocketmine\network\mcpe\protocol\EmoteListPacket;
use pocketmine\network\mcpe\protocol\EmotePacket;
use pocketmine\network\mcpe\protocol\InteractPacket;
use pocketmine\network\mcpe\protocol\InventoryTransactionPacket;
use pocketmine\network\mcpe\protocol\LegacyTelemetryEventPacket;
use pocketmine\network\mcpe\protocol\LevelSoundEventPacket;
use pocketmine\network\mcpe\protocol\MobArmorEquipmentPacket;
use pocketmine\network\mcpe\protocol\MobEffectPacket;
use pocketmine\network\mcpe\protocol\MobEquipmentPacket;
use pocketmine\network\mcpe\protocol\MotionPredictionHintsPacket;
use pocketmine\network\mcpe\protocol\MoveActorAbsolutePacket;
use pocketmine\network\mcpe\protocol\MoveActorDeltaPacket;
use pocketmine\network\mcpe\protocol\MovementEffectPacket;
use pocketmine\network\mcpe\protocol\MovePlayerPacket;
use pocketmine\network\mcpe\protocol\NpcDialoguePacket;
use pocketmine\network\mcpe\protocol\NpcRequestPacket;
use pocketmine\network\mcpe\protocol\PhotoTransferPacket;
use pocketmine\network\mcpe\protocol\PlayerActionPacket;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\PlayerListPacket;
use pocketmine\network\mcpe\protocol\PlayerLocationPacket;
use pocketmine\network\mcpe\protocol\PlayerUpdateEntityOverridesPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\RemoveActorPacket;
use pocketmine\network\mcpe\protocol\RequestPermissionsPacket;
use pocketmine\network\mcpe\protocol\RespawnPacket;
use pocketmine\network\mcpe\protocol\SetActorDataPacket;
use pocketmine\network\mcpe\protocol\SetActorLinkPacket;
use pocketmine\network\mcpe\protocol\SetActorMotionPacket;
use pocketmine\network\mcpe\protocol\SetLocalPlayerAsInitializedPacket;
use pocketmine\network\mcpe\protocol\SetPassengerOfBlockPacket;
use pocketmine\network\mcpe\protocol\SetScoreboardIdentityPacket;
use pocketmine\network\mcpe\protocol\SetScorePacket;
use pocketmine\network\mcpe\protocol\ShowCreditsPacket;
use pocketmine\network\mcpe\protocol\SpawnParticleEffectPacket;
use pocketmine\network\mcpe\protocol\TakeItemActorPacket;
use pocketmine\network\mcpe\protocol\types\AbilitiesData;
use pocketmine\network\mcpe\protocol\types\camera\CameraTargetInstruction;
use pocketmine\network\mcpe\protocol\types\entity\EntityLink;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\network\mcpe\protocol\types\entity\LongMetadataProperty;
use pocketmine\network\mcpe\protocol\types\entity\MetadataProperty;
use pocketmine\network\mcpe\protocol\types\inventory\UseItemOnEntityTransactionData;
use pocketmine\network\mcpe\protocol\types\MapTrackedObject;
use pocketmine\network\mcpe\protocol\types\OverrideUpdateType;
use pocketmine\network\mcpe\protocol\types\PlayerAuthInputVehicleInfo;
use pocketmine\network\mcpe\protocol\types\PlayerLocationType;
use pocketmine\network\mcpe\protocol\UpdateAbilitiesPacket;
use pocketmine\network\mcpe\protocol\UpdateAttributesPacket;
use pocketmine\network\mcpe\protocol\UpdateBlockSyncedPacket;
use pocketmine\network\mcpe\protocol\UpdateEquipPacket;
use pocketmine\network\mcpe\protocol\UpdatePlayerGameTypePacket;
use pocketmine\network\mcpe\protocol\UpdateTradePacket;
use function str_contains;
use function substr;

/**
 * Rewrites the player's runtime and unique entity IDs in both directions by swapping client and backend IDs so another
 * entity on the new backend using the client's ID never collides with the local player.
 */
final class EntityIdRewriter
{
	/** @var array<int, true> */
	private const PACKET_IDS = [
		ActorEventPacket::NETWORK_ID => true,
		ActorPickRequestPacket::NETWORK_ID => true,
		AddActorPacket::NETWORK_ID => true,
		AddItemActorPacket::NETWORK_ID => true,
		AddPaintingPacket::NETWORK_ID => true,
		AddPlayerPacket::NETWORK_ID => true,
		AgentAnimationPacket::NETWORK_ID => true,
		AnimateEntityPacket::NETWORK_ID => true,
		AnimatePacket::NETWORK_ID => true,
		BossEventPacket::NETWORK_ID => true,
		CameraInstructionPacket::NETWORK_ID => true,
		CameraPacket::NETWORK_ID => true,
		ChangeMobPropertyPacket::NETWORK_ID => true,
		ClientboundMapItemDataPacket::NETWORK_ID => true,
		ClientboundStonecutterSetRecipePacket::NETWORK_ID => true,
		ClientMovementPredictionSyncPacket::NETWORK_ID => true,
		CommandBlockUpdatePacket::NETWORK_ID => true,
		CommandOutputPacket::NETWORK_ID => true,
		CommandRequestPacket::NETWORK_ID => true,
		ContainerOpenPacket::NETWORK_ID => true,
		CreatePhotoPacket::NETWORK_ID => true,
		DebugInfoPacket::NETWORK_ID => true,
		EmoteListPacket::NETWORK_ID => true,
		EmotePacket::NETWORK_ID => true,
		InteractPacket::NETWORK_ID => true,
		InventoryTransactionPacket::NETWORK_ID => true,
		LegacyTelemetryEventPacket::NETWORK_ID => true,
		LevelSoundEventPacket::NETWORK_ID => true,
		MobArmorEquipmentPacket::NETWORK_ID => true,
		MobEffectPacket::NETWORK_ID => true,
		MobEquipmentPacket::NETWORK_ID => true,
		MotionPredictionHintsPacket::NETWORK_ID => true,
		MoveActorAbsolutePacket::NETWORK_ID => true,
		MoveActorDeltaPacket::NETWORK_ID => true,
		MovementEffectPacket::NETWORK_ID => true,
		MovePlayerPacket::NETWORK_ID => true,
		NpcDialoguePacket::NETWORK_ID => true,
		NpcRequestPacket::NETWORK_ID => true,
		PhotoTransferPacket::NETWORK_ID => true,
		PlayerActionPacket::NETWORK_ID => true,
		PlayerAuthInputPacket::NETWORK_ID => true,
		PlayerListPacket::NETWORK_ID => true,
		PlayerLocationPacket::NETWORK_ID => true,
		PlayerUpdateEntityOverridesPacket::NETWORK_ID => true,
		RemoveActorPacket::NETWORK_ID => true,
		RequestPermissionsPacket::NETWORK_ID => true,
		RespawnPacket::NETWORK_ID => true,
		SetActorDataPacket::NETWORK_ID => true,
		SetActorLinkPacket::NETWORK_ID => true,
		SetActorMotionPacket::NETWORK_ID => true,
		SetLocalPlayerAsInitializedPacket::NETWORK_ID => true,
		SetPassengerOfBlockPacket::NETWORK_ID => true,
		SetScoreboardIdentityPacket::NETWORK_ID => true,
		SetScorePacket::NETWORK_ID => true,
		ShowCreditsPacket::NETWORK_ID => true,
		SpawnParticleEffectPacket::NETWORK_ID => true,
		TakeItemActorPacket::NETWORK_ID => true,
		UpdateAbilitiesPacket::NETWORK_ID => true,
		UpdateAttributesPacket::NETWORK_ID => true,
		UpdateBlockSyncedPacket::NETWORK_ID => true,
		UpdateEquipPacket::NETWORK_ID => true,
		UpdatePlayerGameTypePacket::NETWORK_ID => true,
		UpdateTradePacket::NETWORK_ID => true,
	];

	/** @var array<int, true> packets that start with the runtime ID of an entity and have no other ID in them */
	private const LEADING_RUNTIME_ID_PACKET_IDS = [
		ActorEventPacket::NETWORK_ID => true,
		MobArmorEquipmentPacket::NETWORK_ID => true,
		MobEffectPacket::NETWORK_ID => true,
		MobEquipmentPacket::NETWORK_ID => true,
		MoveActorAbsolutePacket::NETWORK_ID => true,
		MoveActorDeltaPacket::NETWORK_ID => true,
		SetActorMotionPacket::NETWORK_ID => true,
		UpdateAttributesPacket::NETWORK_ID => true,
	];

	/** @var array<int, true> */
	private const UNIQUE_ID_METADATA_KEYS = [
		EntityMetadataProperties::OWNER_EID => true,
		EntityMetadataProperties::TARGET_EID => true,
		EntityMetadataProperties::SHOOTER_ID => true,
		EntityMetadataProperties::LEAD_HOLDER_EID => true,
		EntityMetadataProperties::WITHER_TARGET_1 => true,
		EntityMetadataProperties::WITHER_TARGET_2 => true,
		EntityMetadataProperties::WITHER_TARGET_3 => true,
		EntityMetadataProperties::TRADING_PLAYER_EID => true,
		EntityMetadataProperties::BALLOON_ATTACHED_ENTITY => true,
		EntityMetadataProperties::PLAYER_AGENT_EID => true,
	];

	private function __construct() {}

	public static function canRewrite(int $packetId) : bool
	{
		return isset(self::PACKET_IDS[$packetId]);
	}

	/**
	 * Returns whether the packet starts with the runtime ID of an entity and has no other ID in it.
	 */
	public static function startsWithRuntimeId(int $packetId) : bool
	{
		return isset(self::LEADING_RUNTIME_ID_PACKET_IDS[$packetId]);
	}

	/**
	 * Swaps $a and $b symmetrically so the mapping is its own inverse in both directions.
	 */
	public static function swap(int $id, int $a, int $b) : int
	{
		if ($a === 0 || $b === 0 || $a === $b) {
			return $id;
		}
		if ($id === $a) {
			return $b;
		}
		if ($id === $b) {
			return $a;
		}

		return $id;
	}

	/**
	 * Rewrites an encoded packet without decoding all of it, which is a lot cheaper for the packets that are sent all
	 * the time. Returns null if the packet has to be decoded and go through rewrite().
	 */
	public static function rewriteRaw(string $buffer, int $packetId, RewriteData $rewriteData) : ?string
	{
		if (isset(self::LEADING_RUNTIME_ID_PACKET_IDS[$packetId])) {
			return self::rewriteLeadingRuntimeId($buffer, $rewriteData);
		}

		// the only ID in there is the one of the vehicle, and most players don't have one
		if (
			$packetId === PlayerAuthInputPacket::NETWORK_ID
			&& !str_contains($buffer, VarInt::packSignedLong($rewriteData->uniqueEntityId))
			&& !str_contains($buffer, VarInt::packSignedLong($rewriteData->originalUniqueEntityId))
		) {
			return $buffer;
		}

		return null;
	}

	private static function rewriteLeadingRuntimeId(string $buffer, RewriteData $rewriteData) : ?string
	{
		try {
			$in = new ByteBufferReader($buffer);
			VarInt::readUnsignedInt($in);
			$headerLength = $in->getOffset();
			$id = VarInt::readUnsignedLong($in);
		} catch (DataDecodeException) {
			return null;
		}

		$swapped = self::swap($id, $rewriteData->entityId, $rewriteData->originalEntityId);
		if ($swapped === $id) {
			return $buffer;
		}

		return substr($buffer, 0, $headerLength) . VarInt::packUnsignedLong($swapped) . substr($buffer, $in->getOffset());
	}

	/**
	 * Rewrites entity IDs inside $packet if any match the player's client or backend IDs.
	 * Returns the rewritten packet (possibly a new instance for immutable packets), or null if nothing changed.
	 */
	public static function rewrite(DataPacket $packet, RewriteData $rewriteData, int $protocolId = ProtocolInfo::CURRENT_PROTOCOL) : ?DataPacket
	{
		if (!$rewriteData->needsRewrite()) {
			return null;
		}

		$clientRid = $rewriteData->entityId;
		$backendRid = $rewriteData->originalEntityId;
		$clientUid = $rewriteData->uniqueEntityId;
		$backendUid = $rewriteData->originalUniqueEntityId;

		$swapRid = static fn(int $id) : int => self::swap($id, $clientRid, $backendRid);
		$swapUid = static fn(int $id) : int => self::swap($id, $clientUid, $backendUid);

		if ($packet instanceof MovePlayerPacket) {
			$changed = self::swapField($packet->actorRuntimeId, $swapRid);
			$changed = self::swapField($packet->ridingActorRuntimeId, $swapRid) || $changed;

			return $changed ? $packet : null;
		}

		if ($packet instanceof SetActorDataPacket) {
			$changed = self::swapField($packet->actorRuntimeId, $swapRid);
			$changed = self::rewriteMetadata($packet->metadata, $swapRid, $swapUid) || $changed;

			return $changed ? $packet : null;
		}

		if (
			$packet instanceof ActorEventPacket
			|| $packet instanceof AnimatePacket
			|| $packet instanceof MobArmorEquipmentPacket
			|| $packet instanceof MobEffectPacket
			|| $packet instanceof MobEquipmentPacket
			|| $packet instanceof MoveActorAbsolutePacket
			|| $packet instanceof MoveActorDeltaPacket
			|| $packet instanceof NpcRequestPacket
			|| $packet instanceof PlayerActionPacket
			|| $packet instanceof RespawnPacket
			|| $packet instanceof SetActorMotionPacket
			|| $packet instanceof SetLocalPlayerAsInitializedPacket
			|| $packet instanceof UpdateAttributesPacket
		) {
			return self::swapField($packet->actorRuntimeId, $swapRid) ? $packet : null;
		}

		if ($packet instanceof InteractPacket) {
			return self::swapField($packet->targetActorRuntimeId, $swapRid) ? $packet : null;
		}

		if ($packet instanceof ShowCreditsPacket) {
			return self::swapField($packet->playerActorRuntimeId, $swapRid) ? $packet : null;
		}

		if ($packet instanceof LegacyTelemetryEventPacket) {
			return self::swapField($packet->playerRuntimeId, $swapRid) ? $packet : null;
		}

		if ($packet instanceof TakeItemActorPacket) {
			$changed = self::swapField($packet->takerActorRuntimeId, $swapRid);
			$changed = self::swapField($packet->itemActorRuntimeId, $swapRid) || $changed;

			return $changed ? $packet : null;
		}

		if ($packet instanceof CommandBlockUpdatePacket) {
			if ($packet->isBlock) {
				return null;
			}

			return self::swapField($packet->minecartActorRuntimeId, $swapRid) ? $packet : null;
		}

		if ($packet instanceof InventoryTransactionPacket) {
			$tr = $packet->trData;
			if ($tr instanceof UseItemOnEntityTransactionData) {
				$oldRid = $tr->getActorRuntimeId();
				$newRid = $swapRid($oldRid);
				if ($newRid !== $oldRid) {
					$packet->trData = UseItemOnEntityTransactionData::new(
						$tr->getActions(),
						$newRid,
						$tr->getActionType(),
						$tr->getHotbarSlot(),
						$tr->getHand(),
						$tr->getItemInHand(),
						$tr->getPlayerPosition(),
						$tr->getClickPosition()
					);

					return $packet;
				}
			}

			return null;
		}

		if ($packet instanceof AddActorPacket) {
			$changed = self::swapField($packet->actorRuntimeId, $swapRid);
			$changed = self::swapField($packet->actorUniqueId, $swapUid) || $changed;
			$changed = self::rewriteMetadata($packet->metadata, $swapRid, $swapUid) || $changed;
			$changed = self::rewriteLinks($packet->links, $swapUid) || $changed;

			return $changed ? $packet : null;
		}

		if ($packet instanceof AddItemActorPacket) {
			$changed = self::swapField($packet->actorRuntimeId, $swapRid);
			$changed = self::swapField($packet->actorUniqueId, $swapUid) || $changed;
			$changed = self::rewriteMetadata($packet->metadata, $swapRid, $swapUid) || $changed;

			return $changed ? $packet : null;
		}

		if ($packet instanceof AddPaintingPacket) {
			$changed = self::swapField($packet->actorRuntimeId, $swapRid);
			$changed = self::swapField($packet->actorUniqueId, $swapUid) || $changed;

			return $changed ? $packet : null;
		}

		if ($packet instanceof AddPlayerPacket) {
			$changed = self::swapField($packet->actorRuntimeId, $swapRid);
			$changed = self::rewriteMetadata($packet->metadata, $swapRid, $swapUid) || $changed;
			$changed = self::rewriteLinks($packet->links, $swapUid) || $changed;
			$newAbilities = self::rewriteAbilities($packet->abilities, $swapUid);
			if ($newAbilities !== null) {
				$packet->abilities = $newAbilities;
				$changed = true;
			}

			return $changed ? $packet : null;
		}

		if (
			$packet instanceof ActorPickRequestPacket
			|| $packet instanceof ContainerOpenPacket
			|| $packet instanceof LevelSoundEventPacket
			|| $packet instanceof RemoveActorPacket
			|| $packet instanceof SpawnParticleEffectPacket
			|| $packet instanceof UpdateBlockSyncedPacket
			|| $packet instanceof UpdateEquipPacket
		) {
			return self::swapField($packet->actorUniqueId, $swapUid) ? $packet : null;
		}

		if ($packet instanceof BossEventPacket) {
			$changed = self::swapField($packet->bossActorUniqueId, $swapUid);
			$changed = self::swapField($packet->playerActorUniqueId, $swapUid) || $changed;

			return $changed ? $packet : null;
		}

		if ($packet instanceof CameraPacket) {
			$changed = self::swapField($packet->cameraActorUniqueId, $swapUid);
			$changed = self::swapField($packet->playerActorUniqueId, $swapUid) || $changed;

			return $changed ? $packet : null;
		}

		if ($packet instanceof UpdateTradePacket) {
			$changed = self::swapField($packet->traderActorUniqueId, $swapUid);
			$changed = self::swapField($packet->playerActorUniqueId, $swapUid) || $changed;

			return $changed ? $packet : null;
		}

		if ($packet instanceof SetActorLinkPacket) {
			$changed = self::swapField($packet->link->fromActorUniqueId, $swapUid);
			$changed = self::swapField($packet->link->toActorUniqueId, $swapUid) || $changed;

			return $changed ? $packet : null;
		}

		if ($packet instanceof CommandRequestPacket || $packet instanceof CommandOutputPacket) {
			return self::swapField($packet->originData->playerActorUniqueId, $swapUid) ? $packet : null;
		}

		if ($packet instanceof PlayerListPacket) {
			$changed = false;
			foreach ($packet->getEntries() as $entry) {
				if (self::swapField($entry->actorUniqueId, $swapUid)) {
					$changed = true;
				}
			}

			return $changed ? $packet : null;
		}

		if ($packet instanceof SetScorePacket) {
			$changed = false;
			foreach ($packet->getEntries() as $entry) {
				if ($entry->actorUniqueId !== null && self::swapField($entry->actorUniqueId, $swapUid)) {
					$changed = true;
				}
			}

			return $changed ? $packet : null;
		}

		if ($packet instanceof SetScoreboardIdentityPacket) {
			$changed = false;
			foreach ($packet->entries as $entry) {
				if ($entry->actorUniqueId !== null && self::swapField($entry->actorUniqueId, $swapUid)) {
					$changed = true;
				}
			}

			return $changed ? $packet : null;
		}

		if ($packet instanceof ClientboundMapItemDataPacket) {
			if ($packet->trackedEntities === null) {
				return null;
			}
			$changed = false;
			foreach ($packet->trackedEntities as $tracked) {
				if ($tracked->type === MapTrackedObject::TYPE_ENTITY && $tracked->actorUniqueId !== null && self::swapField($tracked->actorUniqueId, $swapUid)) {
					$changed = true;
				}
			}

			return $changed ? $packet : null;
		}

		if ($packet instanceof UpdateAbilitiesPacket) {
			$newAbilities = self::rewriteAbilities($packet->getData(), $swapUid);

			return $newAbilities !== null ? UpdateAbilitiesPacket::create($newAbilities) : null;
		}

		if ($packet instanceof UpdatePlayerGameTypePacket) {
			$old = $packet->getPlayerActorUniqueId();
			$new = $swapUid($old);

			return $new !== $old ? UpdatePlayerGameTypePacket::create($packet->getGameMode(), $new, $packet->getTick()) : null;
		}

		if ($packet instanceof RequestPermissionsPacket) {
			$old = $packet->getTargetActorUniqueId();
			$new = $swapUid($old);

			return $new !== $old ? RequestPermissionsPacket::create($new, $packet->getPlayerPermission(), $packet->getCustomFlags()) : null;
		}

		if ($packet instanceof EmotePacket) {
			$old = $packet->getActorRuntimeId();
			$new = $swapRid($old);

			return $new !== $old
				? EmotePacket::create($new, $packet->getEmoteId(), $packet->getEmoteLengthTicks(), $packet->getXboxUserId(), $packet->getPlatformChatId(), $packet->getFlags())
				: null;
		}

		if ($packet instanceof EmoteListPacket) {
			$old = $packet->getPlayerActorRuntimeId();
			$new = $swapRid($old);

			return $new !== $old ? EmoteListPacket::create($new, $packet->getEmoteIds()) : null;
		}

		if ($packet instanceof MotionPredictionHintsPacket) {
			$old = $packet->getActorRuntimeId();
			$new = $swapRid($old);

			return $new !== $old ? MotionPredictionHintsPacket::create($new, $packet->getMotion(), $packet->isOnGround()) : null;
		}

		if ($packet instanceof MovementEffectPacket) {
			$old = $packet->getActorRuntimeId();
			$new = $swapRid($old);

			return $new !== $old ? MovementEffectPacket::create($new, $packet->getEffectType(), $packet->getDuration(), $packet->getTick()) : null;
		}

		if ($packet instanceof AgentAnimationPacket) {
			$old = $packet->getActorRuntimeId();
			$new = $swapRid($old);

			return $new !== $old ? AgentAnimationPacket::create($packet->getAnimationType(), $new) : null;
		}

		if ($packet instanceof AnimateEntityPacket) {
			$ids = $packet->getActorRuntimeIds();
			$changed = false;
			foreach ($ids as $index => $rid) {
				$swapped = $swapRid($rid);
				if ($swapped !== $rid) {
					$ids[$index] = $swapped;
					$changed = true;
				}
			}

			return $changed
				? AnimateEntityPacket::create(
					$packet->getAnimation(),
					$packet->getNextState(),
					$packet->getStopExpression(),
					$packet->getStopExpressionVersion(),
					$packet->getController(),
					$packet->getBlendOutTime(),
					$ids
				)
				: null;
		}

		if ($packet instanceof DebugInfoPacket) {
			$old = $packet->getActorUniqueId();
			$new = $swapUid($old);

			return $new !== $old ? DebugInfoPacket::create($new, $packet->getData()) : null;
		}

		if ($packet instanceof ClientboundStonecutterSetRecipePacket) {
			$old = $packet->getPlayerActorUniqueId();
			$new = $swapUid($old);

			return $new !== $old ? ClientboundStonecutterSetRecipePacket::create($new, $packet->getContainerId(), $packet->getRecipeIndex()) : null;
		}

		if ($packet instanceof CreatePhotoPacket) {
			$old = $packet->getActorUniqueId();
			$new = $swapUid($old);

			return $new !== $old ? CreatePhotoPacket::create($new, $packet->getPhotoName(), $packet->getPhotoItemName()) : null;
		}

		if ($packet instanceof NpcDialoguePacket) {
			$old = $packet->getNpcActorUniqueId();
			$new = $swapUid($old);

			return $new !== $old
				? NpcDialoguePacket::create($new, $packet->getActionType(), $packet->getDialogue(), $packet->getSceneName(), $packet->getNpcName(), $packet->getActionJson())
				: null;
		}

		if ($packet instanceof PhotoTransferPacket) {
			$old = $packet->getOwnerActorUniqueId();
			$new = $swapUid($old);

			return $new !== $old
				? PhotoTransferPacket::create(
					$packet->getPhotoName(),
					$packet->getPhotoData(),
					$packet->getBookId(),
					$packet->getType(),
					$packet->getSourceType(),
					$new,
					$packet->getNewPhotoName()
				)
				: null;
		}

		if ($packet instanceof SetPassengerOfBlockPacket) {
			$old = $packet->getActorUniqueId();
			$new = $swapUid($old);

			return $new !== $old ? SetPassengerOfBlockPacket::create($new, $packet->getPassengerData()) : null;
		}

		if ($packet instanceof PlayerLocationPacket) {
			$old = $packet->getActorUniqueId();
			$new = $swapUid($old);
			if ($new === $old) {
				return null;
			}

			return $packet->getType() === PlayerLocationType::PLAYER_LOCATION_COORDINATES && $packet->getPosition() !== null
				? PlayerLocationPacket::createCoordinates($new, $packet->getPosition())
				: PlayerLocationPacket::createHide($new);
		}

		if ($packet instanceof PlayerUpdateEntityOverridesPacket) {
			$old = $packet->getActorUniqueId();
			$new = $protocolId >= ProtocolInfo::PROTOCOL_1_26_40 ? $swapUid($old) : $swapRid($old);
			if ($new === $old) {
				return null;
			}

			return match ($packet->getUpdateType()) {
				OverrideUpdateType::SET_INT_OVERRIDE => PlayerUpdateEntityOverridesPacket::createIntOverride($new, $packet->getPropertyIndex(), $packet->getIntOverrideValue() ?? 0),
				OverrideUpdateType::SET_FLOAT_OVERRIDE => PlayerUpdateEntityOverridesPacket::createFloatOverride($new, $packet->getPropertyIndex(), $packet->getFloatOverrideValue() ?? 0.0),
				OverrideUpdateType::CLEAR_OVERRIDES => PlayerUpdateEntityOverridesPacket::createClearOverrides($new, $packet->getPropertyIndex()),
				OverrideUpdateType::REMOVE_OVERRIDE => PlayerUpdateEntityOverridesPacket::createRemoveOverride($new, $packet->getPropertyIndex()),
			};
		}

		if ($packet instanceof ClientMovementPredictionSyncPacket) {
			$old = $packet->getActorUniqueId();
			$new = $swapUid($old);

			return $new !== $old
				? ClientMovementPredictionSyncPacket::create(
					$packet->getFlags(),
					$packet->getScale(),
					$packet->getWidth(),
					$packet->getHeight(),
					$packet->getMovementSpeed(),
					$packet->getUnderwaterMovementSpeed(),
					$packet->getLavaMovementSpeed(),
					$packet->getJumpStrength(),
					$packet->getHealth(),
					$packet->getHunger(),
					$packet->getFrictionModifier(),
					$packet->getBounciness(),
					$packet->getAirDragModifier(),
					$new,
					$packet->getActorFlyingState()
				)
				: null;
		}

		if ($packet instanceof ChangeMobPropertyPacket) {
			$old = $packet->getActorUniqueId();
			$new = $swapUid($old);
			if ($new === $old) {
				return null;
			}
			if ($packet->getStringValue() !== '') {
				return ChangeMobPropertyPacket::stringValue($new, $packet->getPropertyName(), $packet->getStringValue());
			}
			if ($packet->getIntValue() !== 0) {
				return ChangeMobPropertyPacket::intValue($new, $packet->getPropertyName(), $packet->getIntValue());
			}
			if ($packet->getFloatValue() !== 0.0) {
				return ChangeMobPropertyPacket::floatValue($new, $packet->getPropertyName(), $packet->getFloatValue());
			}

			return ChangeMobPropertyPacket::boolValue($new, $packet->getPropertyName(), $packet->isBoolValue());
		}

		if ($packet instanceof CameraInstructionPacket) {
			$target = $packet->getTarget();
			$newTarget = $target;
			$changed = false;
			if ($target !== null) {
				$oldTargetId = $target->getActorUniqueId();
				$newTargetId = $swapUid($oldTargetId);
				if ($newTargetId !== $oldTargetId) {
					$newTarget = new CameraTargetInstruction($target->getTargetCenterOffset(), $newTargetId);
					$changed = true;
				}
			}

			$attach = $packet->getAttachToEntity();
			$newAttach = $attach;
			if ($attach !== null) {
				$swappedAttach = $swapUid($attach);
				if ($swappedAttach !== $attach) {
					$newAttach = $swappedAttach;
					$changed = true;
				}
			}

			return $changed
				? CameraInstructionPacket::create(
					$packet->getSet(),
					$packet->getClear(),
					$packet->getFade(),
					$newTarget,
					$packet->getRemoveTarget(),
					$packet->getFieldOfView(),
					$packet->getSpline(),
					$newAttach,
					$packet->getDetachFromEntity()
				)
				: null;
		}

		if ($packet instanceof PlayerAuthInputPacket) {
			$vehicleInfo = $packet->getVehicleInfo();
			if ($vehicleInfo === null) {
				return null;
			}
			$oldVehicleId = $vehicleInfo->getPredictedVehicleActorUniqueId();
			$newVehicleId = $swapUid($oldVehicleId);
			if ($newVehicleId === $oldVehicleId) {
				return null;
			}

			return PlayerAuthInputPacket::create(
				$packet->getPosition(),
				$packet->getPitch(),
				$packet->getYaw(),
				$packet->getHeadYaw(),
				$packet->getMoveVecX(),
				$packet->getMoveVecZ(),
				$packet->getInputFlags(),
				$packet->getInputMode(),
				$packet->getPlayMode(),
				$packet->getInteractionMode(),
				$packet->getVrGazeDirection(),
				$packet->getInteractRotation(),
				$packet->getTick(),
				$packet->getDelta(),
				$packet->getItemInteractionData(),
				$packet->getItemStackRequest(),
				$packet->getBlockActions(),
				new PlayerAuthInputVehicleInfo($vehicleInfo->getVehicleRotation(), $newVehicleId),
				$packet->getAnalogMoveVecX(),
				$packet->getAnalogMoveVecZ(),
				$packet->getCameraOrientation(),
				$packet->getRawMove()
			);
		}

		return null;
	}

	/**
	 * @param \Closure(int) : int $swapper
	 */
	private static function swapField(int &$field, \Closure $swapper) : bool
	{
		$new = $swapper($field);
		if ($new !== $field) {
			$field = $new;

			return true;
		}

		return false;
	}

	/**
	 * @param array<int, MetadataProperty> $metadata
	 * @param \Closure(int) : int          $swapRid
	 * @param \Closure(int) : int          $swapUid
	 */
	private static function rewriteMetadata(array &$metadata, \Closure $swapRid, \Closure $swapUid) : bool
	{
		$changed = false;
		foreach ($metadata as $key => $property) {
			if (!$property instanceof LongMetadataProperty) {
				continue;
			}
			if (isset(self::UNIQUE_ID_METADATA_KEYS[$key])) {
				$old = $property->getValue();
				$new = $swapUid($old);
				if ($new !== $old) {
					$metadata[$key] = new LongMetadataProperty($new);
					$changed = true;
				}
			} elseif ($key === EntityMetadataProperties::BASE_RUNTIME_ID) {
				$old = $property->getValue();
				$new = $swapRid($old);
				if ($new !== $old) {
					$metadata[$key] = new LongMetadataProperty($new);
					$changed = true;
				}
			}
		}

		return $changed;
	}

	/**
	 * @param EntityLink[]        $links
	 * @param \Closure(int) : int $swapUid
	 */
	private static function rewriteLinks(array $links, \Closure $swapUid) : bool
	{
		$changed = false;
		foreach ($links as $link) {
			$changed = self::swapField($link->fromActorUniqueId, $swapUid) || $changed;
			$changed = self::swapField($link->toActorUniqueId, $swapUid) || $changed;
		}

		return $changed;
	}

	/**
	 * @param \Closure(int) : int $swapUid
	 */
	private static function rewriteAbilities(AbilitiesData $abilities, \Closure $swapUid) : ?AbilitiesData
	{
		$old = $abilities->getTargetActorUniqueId();
		$new = $swapUid($old);
		if ($new === $old) {
			return null;
		}

		return new AbilitiesData(
			$abilities->getCommandPermission(),
			$abilities->getPlayerPermission(),
			$new,
			$abilities->getAbilityLayers()
		);
	}
}
