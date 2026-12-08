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

use aquarelay\network\handler\downstream\AbstractDownstreamPacketHandler;
use aquarelay\network\handler\upstream\AbstractUpstreamPacketHandler;
use aquarelay\network\PacketRelay;
use PHPUnit\Framework\TestCase;
use pmmp\encoding\VarInt;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\ActorEventPacket;
use pocketmine\network\mcpe\protocol\AddActorPacket;
use pocketmine\network\mcpe\protocol\AddItemActorPacket;
use pocketmine\network\mcpe\protocol\AddPaintingPacket;
use pocketmine\network\mcpe\protocol\AddPlayerPacket;
use pocketmine\network\mcpe\protocol\BossEventPacket;
use pocketmine\network\mcpe\protocol\CommandRequestPacket;
use pocketmine\network\mcpe\protocol\EmotePacket;
use pocketmine\network\mcpe\protocol\InteractPacket;
use pocketmine\network\mcpe\protocol\InventoryTransactionPacket;
use pocketmine\network\mcpe\protocol\MobArmorEquipmentPacket;
use pocketmine\network\mcpe\protocol\MobEffectPacket;
use pocketmine\network\mcpe\protocol\MobEquipmentPacket;
use pocketmine\network\mcpe\protocol\MoveActorAbsolutePacket;
use pocketmine\network\mcpe\protocol\MoveActorDeltaPacket;
use pocketmine\network\mcpe\protocol\MovePlayerPacket;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\RemoveActorPacket;
use pocketmine\network\mcpe\protocol\SetActorDataPacket;
use pocketmine\network\mcpe\protocol\SetActorLinkPacket;
use pocketmine\network\mcpe\protocol\SetActorMotionPacket;
use pocketmine\network\mcpe\protocol\SetScorePacket;
use pocketmine\network\mcpe\protocol\TakeItemActorPacket;
use pocketmine\network\mcpe\protocol\types\AbilitiesData;
use pocketmine\network\mcpe\protocol\types\command\CommandOriginData;
use pocketmine\network\mcpe\protocol\types\command\CommandPermissions;
use pocketmine\network\mcpe\protocol\types\entity\EntityLink;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\network\mcpe\protocol\types\entity\LongMetadataProperty;
use pocketmine\network\mcpe\protocol\types\entity\PropertySyncData;
use pocketmine\network\mcpe\protocol\types\GameMode;
use pocketmine\network\mcpe\protocol\types\inventory\HandSlot;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStack;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStackWrapper;
use pocketmine\network\mcpe\protocol\types\inventory\UseItemOnEntityTransactionData;
use pocketmine\network\mcpe\protocol\types\PlayerPermissions;
use pocketmine\network\mcpe\protocol\types\ScorePacketEntry;
use pocketmine\network\mcpe\protocol\types\ScorePacketEntryAction;
use pocketmine\network\mcpe\protocol\UpdateAbilitiesPacket;
use pocketmine\network\mcpe\protocol\UpdateAttributesPacket;
use Ramsey\Uuid\Uuid;

/**
 * Tests for EntityIdRewriter bidirectional swapping, collision avoidance, and PacketRelay integration.
 */
final class EntityIdRewriterTest extends TestCase
{
	public function testSwapIsSymmetricAndCollisionFree() : void
	{
		// Client local player is 1, new backend local player is 5.
		self::assertSame(1, EntityIdRewriter::swap(5, 1, 5));
		self::assertSame(5, EntityIdRewriter::swap(1, 1, 5));
		self::assertSame(99, EntityIdRewriter::swap(99, 1, 5));

		// Identity when equal or unset.
		self::assertSame(5, EntityIdRewriter::swap(5, 5, 5));
		self::assertSame(5, EntityIdRewriter::swap(5, 0, 5));
	}

	public function testRawRewriteMatchesDecodedRewriteOnEveryProtocol() : void
	{
		$rw = new RewriteData();
		$rw->entityId = 1;
		$rw->originalEntityId = 300000;
		$rw->uniqueEntityId = 1;
		$rw->originalUniqueEntityId = 300000;

		foreach (ProtocolInfo::ACCEPTED_PROTOCOL as $protocol) {
			foreach ([1, 300000, 77] as $id) {
				$air = ItemStackWrapper::legacy(ItemStack::null());
				$delta = new MoveActorDeltaPacket();
				$delta->actorRuntimeId = $id;
				$delta->xPos = 1.5;
				$delta->yaw = 90.0;
				$packets = [
					$delta,
					ActorEventPacket::create($id, 2, 0, null),
					MobArmorEquipmentPacket::create($id, $air, $air, $air, $air, $air),
					MobEffectPacket::add($id, false, 1, 0, true, 100, 5, false),
					MobEquipmentPacket::create($id, $air, 0, 0, 0),
					MoveActorAbsolutePacket::create($id, new Vector3(1, 2, 3), 0.0, 0.0, 0.0, 0),
					SetActorMotionPacket::create($id, new Vector3(1, 2, 3), 5),
					UpdateAttributesPacket::create($id, [], 5),
				];
				foreach ($packets as $packet) {
					$packet->recipientSubId = 1;
					$raw = PacketRelay::encode($packet, $protocol);
					$decoded = PacketRelay::decode($raw, $protocol);
					$expected = PacketRelay::encode(EntityIdRewriter::rewrite($decoded, $rw, $protocol) ?? $decoded, $protocol);

					self::assertSame($expected, EntityIdRewriter::rewriteRaw($raw, $packet->pid(), $rw), $packet->getName() . " on $protocol");
				}
			}
		}
	}

	public function testRawRewriteLeavesOtherPacketsToTheDecoder() : void
	{
		$rw = new RewriteData();
		$rw->entityId = 1;
		$rw->originalEntityId = 5;

		self::assertNull(EntityIdRewriter::rewriteRaw(PacketRelay::encode(RemoveActorPacket::create(5), ProtocolInfo::CURRENT_PROTOCOL), RemoveActorPacket::NETWORK_ID, $rw));
		// nothing after the header
		self::assertNull(EntityIdRewriter::rewriteRaw(VarInt::packUnsignedInt(SetActorMotionPacket::NETWORK_ID), SetActorMotionPacket::NETWORK_ID, $rw));
	}

	public function testPlayerInputIsOnlyDecodedIfItCanContainThePlayer() : void
	{
		$rw = new RewriteData();
		$rw->uniqueEntityId = -4294967295;
		$rw->originalUniqueEntityId = -8589934591;

		$id = PlayerAuthInputPacket::NETWORK_ID;
		$header = VarInt::packUnsignedInt($id);

		self::assertSame($header . 'input', EntityIdRewriter::rewriteRaw($header . 'input', $id, $rw));
		self::assertNull(EntityIdRewriter::rewriteRaw($header . VarInt::packSignedLong(-4294967295), $id, $rw));
		self::assertNull(EntityIdRewriter::rewriteRaw($header . VarInt::packSignedLong(-8589934591), $id, $rw));
	}

	public function testRuntimeAndUniqueIdsAreSwappedIndependently() : void
	{
		$rw = new RewriteData();
		$rw->entityId = 1;
		$rw->originalEntityId = 10;
		$rw->uniqueEntityId = 100;
		$rw->originalUniqueEntityId = 200;

		// Another mob on the new backend happens to use client's runtime ID (1) and unique ID (100).
		$mob = AddActorPacket::create(
			100,
			1,
			'minecraft:zombie',
			Vector3::zero(),
			null,
			0.0,
			0.0,
			0.0,
			0.0,
			[],
			[EntityMetadataProperties::TARGET_EID => new LongMetadataProperty(200)],
			new PropertySyncData([], []),
			[new EntityLink(200, 100, EntityLink::TYPE_RIDER, false, false, 0.0)],
			null
		);

		$rewritten = EntityIdRewriter::rewrite($mob, $rw);
		self::assertInstanceOf(AddActorPacket::class, $rewritten);
		// Mob's IDs swapped to backend player's IDs (10, 200) so it never collides with client player (1, 100).
		self::assertSame(10, $rewritten->actorRuntimeId);
		self::assertSame(200, $rewritten->actorUniqueId);
		// Mob's target was backend player (200), now points to client player (100).
		$targetProp = $rewritten->metadata[EntityMetadataProperties::TARGET_EID];
		self::assertInstanceOf(LongMetadataProperty::class, $targetProp);
		self::assertSame(100, $targetProp->getValue());
		// Link swapped symmetrically.
		self::assertSame(100, $rewritten->links[0]->fromActorUniqueId);
		self::assertSame(200, $rewritten->links[0]->toActorUniqueId);

		// Applying rewrite again restores the exact original IDs (involution).
		$restored = EntityIdRewriter::rewrite($rewritten, $rw);
		self::assertInstanceOf(AddActorPacket::class, $restored);
		self::assertSame(1, $restored->actorRuntimeId);
		self::assertSame(100, $restored->actorUniqueId);
		$restoredTarget = $restored->metadata[EntityMetadataProperties::TARGET_EID];
		self::assertInstanceOf(LongMetadataProperty::class, $restoredTarget);
		self::assertSame(200, $restoredTarget->getValue());
	}

	public function testUnrelatedEntityPacketReturnsNullForZeroReencode() : void
	{
		$rw = new RewriteData();
		$rw->entityId = 1;
		$rw->originalEntityId = 5;
		$rw->uniqueEntityId = 1;
		$rw->originalUniqueEntityId = 5;

		$move = MovePlayerPacket::simple(42, Vector3::zero(), 0.0, 0.0, 0.0, MovePlayerPacket::MODE_NORMAL, true, 0, 0);
		self::assertNull(EntityIdRewriter::rewrite($move, $rw));

		$remove = RemoveActorPacket::create(42);
		self::assertNull(EntityIdRewriter::rewrite($remove, $rw));
	}

	public function testImmutableAndNestedPacketsAreRewritten() : void
	{
		$rw = new RewriteData();
		$rw->entityId = 2;
		$rw->originalEntityId = 7;
		$rw->uniqueEntityId = 20;
		$rw->originalUniqueEntityId = 70;

		// UpdateAbilitiesPacket (immutable)
		$abilities = UpdateAbilitiesPacket::create(new AbilitiesData(CommandPermissions::NORMAL, PlayerPermissions::MEMBER, 70, []));
		$rewrittenAbilities = EntityIdRewriter::rewrite($abilities, $rw);
		self::assertInstanceOf(UpdateAbilitiesPacket::class, $rewrittenAbilities);
		self::assertSame(20, $rewrittenAbilities->getData()->getTargetActorUniqueId());

		// AddPlayerPacket (mutable packet with immutable AbilitiesData)
		$addPlayer = AddPlayerPacket::create(
			Uuid::uuid4(),
			'OtherPlayer',
			2,
			'',
			Vector3::zero(),
			null,
			0.0,
			0.0,
			0.0,
			ItemStackWrapper::legacy(ItemStack::null()),
			GameMode::SURVIVAL,
			[],
			new PropertySyncData([], []),
			new AbilitiesData(CommandPermissions::NORMAL, PlayerPermissions::MEMBER, 20, []),
			[],
			null,
			'',
			0
		);
		$rewrittenAddPlayer = EntityIdRewriter::rewrite($addPlayer, $rw);
		self::assertInstanceOf(AddPlayerPacket::class, $rewrittenAddPlayer);
		self::assertSame(7, $rewrittenAddPlayer->actorRuntimeId);
		self::assertSame(70, $rewrittenAddPlayer->abilities->getTargetActorUniqueId());

		// InventoryTransactionPacket attacking entity that was swapped to runtime ID 7 on client -> becomes 2 on backend
		$tx = InventoryTransactionPacket::create(
			0,
			[],
			UseItemOnEntityTransactionData::new(
				[],
				7,
				UseItemOnEntityTransactionData::ACTION_ATTACK,
				0,
				HandSlot::MAINHAND,
				ItemStackWrapper::legacy(ItemStack::null()),
				Vector3::zero(),
				Vector3::zero()
			)
		);
		$rewrittenTx = EntityIdRewriter::rewrite($tx, $rw);
		self::assertInstanceOf(InventoryTransactionPacket::class, $rewrittenTx);
		self::assertInstanceOf(UseItemOnEntityTransactionData::class, $rewrittenTx->trData);
		self::assertSame(2, $rewrittenTx->trData->getActorRuntimeId());

		// EmotePacket (immutable)
		$emote = EmotePacket::create(7, 'wave', 20, '', '', 0);
		$rewrittenEmote = EntityIdRewriter::rewrite($emote, $rw);
		self::assertInstanceOf(EmotePacket::class, $rewrittenEmote);
		self::assertSame(2, $rewrittenEmote->getActorRuntimeId());

		// BossEventPacket, SetActorLinkPacket, SetScorePacket, TakeItemActorPacket, InteractPacket, CommandRequestPacket
		$boss = BossEventPacket::show(20, 'Boss', 1.0);
		$boss->playerActorUniqueId = 70;
		self::assertNotNull(EntityIdRewriter::rewrite($boss, $rw));
		self::assertSame(70, $boss->bossActorUniqueId);
		self::assertSame(20, $boss->playerActorUniqueId);

		$link = SetActorLinkPacket::create(new EntityLink(70, 99, EntityLink::TYPE_RIDER, false, false, 0.0));
		self::assertNotNull(EntityIdRewriter::rewrite($link, $rw));
		self::assertSame(20, $link->link->fromActorUniqueId);
		self::assertSame(99, $link->link->toActorUniqueId);

		$scoreEntry = new ScorePacketEntry();
		$scoreEntry->scoreboardId = 1;
		$scoreEntry->objectiveName = 'obj';
		$scoreEntry->score = 10;
		$scoreEntry->action = ScorePacketEntryAction::CHANGE_PLAYER;
		$scoreEntry->actorUniqueId = 70;
		$score = SetScorePacket::create([$scoreEntry]);
		self::assertNotNull(EntityIdRewriter::rewrite($score, $rw));
		self::assertSame(20, $score->getEntries()[0]->actorUniqueId);

		$take = TakeItemActorPacket::create(7, 2);
		self::assertNotNull(EntityIdRewriter::rewrite($take, $rw));
		self::assertSame(2, $take->takerActorRuntimeId);
		self::assertSame(7, $take->itemActorRuntimeId);

		$interact = new InteractPacket();
		$interact->action = InteractPacket::ACTION_OPEN_INVENTORY;
		$interact->targetActorRuntimeId = 2;
		self::assertNotNull(EntityIdRewriter::rewrite($interact, $rw));
		self::assertSame(7, $interact->targetActorRuntimeId);

		$origin = new CommandOriginData();
		$origin->type = CommandOriginData::ORIGIN_PLAYER;
		$origin->uuid = Uuid::uuid4();
		$origin->requestId = '';
		$origin->playerActorUniqueId = 20;
		$cmd = CommandRequestPacket::create('/say hi', $origin, false, 'latest', 0);
		self::assertNotNull(EntityIdRewriter::rewrite($cmd, $rw));
		self::assertSame(70, $cmd->originData->playerActorUniqueId);

		// SetActorDataPacket metadata rewrite
		$meta = SetActorDataPacket::create(
			7,
			[
				EntityMetadataProperties::OWNER_EID => new LongMetadataProperty(70),
				EntityMetadataProperties::BASE_RUNTIME_ID => new LongMetadataProperty(2),
			],
			new PropertySyncData([], []),
			0
		);
		self::assertNotNull(EntityIdRewriter::rewrite($meta, $rw));
		self::assertSame(2, $meta->actorRuntimeId);
		$ownerProp = $meta->metadata[EntityMetadataProperties::OWNER_EID];
		$baseProp = $meta->metadata[EntityMetadataProperties::BASE_RUNTIME_ID];
		self::assertInstanceOf(LongMetadataProperty::class, $ownerProp);
		self::assertInstanceOf(LongMetadataProperty::class, $baseProp);
		self::assertSame(20, $ownerProp->getValue());
		self::assertSame(7, $baseProp->getValue());
	}

	public function testPacketRelayRewritesBeforeDownstreamHandlerAndAfterUpstreamHandler() : void
	{
		$rw = new RewriteData();
		$rw->entityId = 1;
		$rw->originalEntityId = 5;
		$rw->uniqueEntityId = 10;
		$rw->originalUniqueEntityId = 50;

		$tracked = [];
		$downstream = new class($tracked) extends AbstractDownstreamPacketHandler {
			/** @param array<int, int> $tracked */
			public function __construct(public array &$tracked) {}

			public function handleAddItemActor(AddItemActorPacket $packet) : bool
			{
				$this->tracked[$packet->actorUniqueId] = $packet->actorUniqueId;

				return false;
			}

			public function handleAddPainting(AddPaintingPacket $packet) : bool
			{
				$this->tracked[$packet->actorUniqueId] = $packet->actorUniqueId;

				return false;
			}

			public function handleRemoveActor(RemoveActorPacket $packet) : bool
			{
				unset($this->tracked[$packet->actorUniqueId]);

				return false;
			}
		};

		// Backend spawns item with unique ID 10 (colliding with client's own unique ID 10).
		$itemRaw = PacketRelay::encode(
			AddItemActorPacket::create(10, 1, ItemStackWrapper::legacy(ItemStack::null()), Vector3::zero(), null, [], false),
			ProtocolInfo::CURRENT_PROTOCOL
		);
		$outRaw = PacketRelay::toClient($itemRaw, $downstream, ProtocolInfo::CURRENT_PROTOCOL, $rw);
		self::assertNotNull($outRaw);
		self::assertNotSame($itemRaw, $outRaw);

		$decodedItem = PacketRelay::decode($outRaw, ProtocolInfo::CURRENT_PROTOCOL);
		self::assertInstanceOf(AddItemActorPacket::class, $decodedItem);
		// Rewritten to unique ID 50 and runtime ID 5, and handler tracked client-side unique ID 50.
		self::assertSame(50, $decodedItem->actorUniqueId);
		self::assertSame(5, $decodedItem->actorRuntimeId);
		self::assertSame([50 => 50], $tracked);

		// Backend removes item with unique ID 10 -> rewritten to 50 -> removed from tracking!
		$removeRaw = PacketRelay::encode(RemoveActorPacket::create(10), ProtocolInfo::CURRENT_PROTOCOL);
		$outRemove = PacketRelay::toClient($removeRaw, $downstream, ProtocolInfo::CURRENT_PROTOCOL, $rw);
		self::assertNotNull($outRemove);
		$decodedRemove = PacketRelay::decode($outRemove, ProtocolInfo::CURRENT_PROTOCOL);
		self::assertInstanceOf(RemoveActorPacket::class, $decodedRemove);
		self::assertSame(50, $decodedRemove->actorUniqueId);
		self::assertSame([], $tracked);

		// Upstream client sends MovePlayer with client runtime ID 1 -> rewritten to backend runtime ID 5.
		$upstream = new class extends AbstractUpstreamPacketHandler {
			public function __construct() {}

			public function shouldForwardUnhandled() : bool
			{
				return true;
			}
		};
		$moveRaw = PacketRelay::encode(
			MovePlayerPacket::simple(1, Vector3::zero(), 0.0, 0.0, 0.0, MovePlayerPacket::MODE_NORMAL, true, 0, 0),
			ProtocolInfo::CURRENT_PROTOCOL
		);
		$outMove = PacketRelay::toBackend($moveRaw, $upstream, ProtocolInfo::CURRENT_PROTOCOL, $rw);
		self::assertNotNull($outMove);
		$decodedMove = PacketRelay::decode($outMove, ProtocolInfo::CURRENT_PROTOCOL);
		self::assertInstanceOf(MovePlayerPacket::class, $decodedMove);
		self::assertSame(5, $decodedMove->actorRuntimeId);
	}
}
