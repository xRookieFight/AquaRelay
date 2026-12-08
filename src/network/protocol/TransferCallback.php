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

use aquarelay\network\backend\BackendConnection;
use aquarelay\network\handler\downstream\DownstreamInGameHandler;
use aquarelay\player\Player;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\NetworkChunkPublisherUpdatePacket;
use pocketmine\network\mcpe\protocol\RequestChunkRadiusPacket;
use pocketmine\network\mcpe\protocol\SetLocalPlayerAsInitializedPacket;
use pocketmine\network\mcpe\protocol\types\BlockPosition;
use function count;
use function strlen;

class TransferCallback
{
	public const PHASE_RESET = 0;
	public const PHASE_1 = 1;
	public const PHASE_2 = 2;

	public const MAX_BUFFERED_PACKETS = 4096;
	public const MAX_BUFFERED_BYTES = 32 * 1024 * 1024;

	private int $phase = self::PHASE_1;

	/** @var ClientboundPacket[] */
	private array $bufferedPackets = [];

	/** @var string[] */
	private array $bufferedRawPackets = [];
	private int $bufferedBytes = 0;

	public function __construct(
		private readonly Player $player,
		private readonly int $targetDimension,
		private readonly ?BackendConnection $connection = null,
		private readonly int $maxBufferedPackets = self::MAX_BUFFERED_PACKETS,
		private readonly int $maxBufferedBytes = self::MAX_BUFFERED_BYTES
	) {}

	public function bufferPacket(ClientboundPacket $packet) : void
	{
		if (count($this->bufferedPackets) < $this->maxBufferedPackets) {
			$this->bufferedPackets[] = $packet;
		}
	}

	/**
	 * Buffers a raw backend packet while the client is changing dimensions. Returns false if the buffer limit is reached.
	 */
	public function bufferRaw(string $buffer) : bool
	{
		$size = strlen($buffer);
		if (count($this->bufferedRawPackets) >= $this->maxBufferedPackets || ($this->bufferedBytes + $size) > $this->maxBufferedBytes) {
			return false;
		}

		$this->bufferedRawPackets[] = $buffer;
		$this->bufferedBytes += $size;

		return true;
	}

	/**
	 * @return string[]
	 */
	public function getBufferedRawPackets() : array
	{
		return $this->bufferedRawPackets;
	}

	public function onDimChangeSuccess() : bool
	{
		return match ($this->phase) {
			self::PHASE_1 => $this->handlePhase1(),
			self::PHASE_2 => $this->handlePhase2(),
			default => false,
		};
	}

	private function handlePhase1() : bool
	{
		$this->phase = self::PHASE_2;
		$rewriteData = $this->player->getRewriteData();
		$session = $this->player->getNetworkSession();

		if ($rewriteData->dimension === $this->targetDimension) {
			return $this->handlePhase2();
		}

		$spawnPos = $rewriteData->spawnPosition ?? new Vector3(0, 64, 0);
		$fakePosition = $spawnPos->add(-2000, 0, -2000);

		PlayerRewriteUtils::injectPosition(
			$session,
			$fakePosition,
			$rewriteData->pitch,
			$rewriteData->yaw,
			$rewriteData->entityId
		);

		$rewriteData->dimension = $this->targetDimension;

		PlayerRewriteUtils::injectDimensionChange(
			$session,
			$this->targetDimension,
			$fakePosition,
			$rewriteData->entityId,
			true
		);

		return true;
	}

	private function handlePhase2() : bool
	{
		$this->phase = self::PHASE_RESET;

		$rewriteData = $this->player->getRewriteData();
		$session = $this->player->getNetworkSession();

		$rewriteData->transferCallback = null;
		$rewriteData->postTransferSpawnInitialized = false;

		$downstream = $this->connection ?? $this->player->getDownstream();
		if ($downstream === null || !$downstream->isConnected() || $downstream !== $this->player->getDownstream()) {
			$this->bufferedPackets = [];
			$this->bufferedRawPackets = [];
			$this->bufferedBytes = 0;

			return true;
		}

		PlayerRewriteUtils::injectStopSound($session);

		$spawnPos = $rewriteData->spawnPosition ?? new Vector3(0, 64, 0);
		$rewriteData->dimension = $this->targetDimension;

		PlayerRewriteUtils::injectPosition(
			$session,
			$spawnPos,
			$rewriteData->pitch,
			$rewriteData->yaw,
			$rewriteData->entityId
		);

		$downstream->sendGamePacket(SetLocalPlayerAsInitializedPacket::create($rewriteData->originalEntityId));

		$inGameHandler = new DownstreamInGameHandler(
			$this->player,
			$this->player->getServer()->getLogger(),
			$downstream instanceof BackendConnection ? $downstream : null
		);
		if ($downstream instanceof BackendConnection) {
			$downstream->setHandler($inGameHandler);
		}

		foreach ($this->bufferedPackets as $buffered) {
			$session->sendDataPacket($buffered);
		}
		$this->bufferedPackets = [];

		$rawPackets = $this->bufferedRawPackets;
		$this->bufferedRawPackets = [];
		$this->bufferedBytes = 0;

		if ($rawPackets !== [] && $downstream instanceof BackendConnection) {
			$downstream->replay($rawPackets);
		}

		$this->player->onTransferCompleted();

		$this->player->getServer()->getScheduler()->scheduleDelayed(function () use ($session, $downstream, $spawnPos) : void {
			if (!$session->isConnected() || !$downstream->isConnected() || $this->player->getDownstream() !== $downstream) {
				return;
			}

			$session->sendDataPacket(NetworkChunkPublisherUpdatePacket::create(
				new BlockPosition((int) $spawnPos->x, (int) $spawnPos->y, (int) $spawnPos->z),
				8 * 16,
				[]
			));

			$chunkRadiusPacket = new RequestChunkRadiusPacket();
			$chunkRadiusPacket->radius = 8;
			$chunkRadiusPacket->maxRadius = 8;

			$downstream->sendGamePacket($chunkRadiusPacket);
		}, 10);

		$session->getLogger()->debug('Transfer completed successfully');

		return true;
	}

	public function onTransferFailed() : void
	{
		$rewriteData = $this->player->getRewriteData();
		$rewriteData->transferCallback = null;
		$this->bufferedPackets = [];
		$this->bufferedRawPackets = [];
		$this->bufferedBytes = 0;

		$this->player->getNetworkSession()->getLogger()->warning('Transfer failed, attempting fallback');
		$this->player->tryFallbackOrDisconnect();
	}

	public function getPhase() : int
	{
		return $this->phase;
	}
}
