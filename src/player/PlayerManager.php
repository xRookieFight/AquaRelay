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

namespace aquarelay\player;

use aquarelay\network\NetworkSession;
use aquarelay\utils\LoginData;
use pocketmine\network\mcpe\protocol\LoginPacket;
use Ramsey\Uuid\UuidInterface;
use function array_filter;
use function array_values;
use function spl_object_hash;
use function strtolower;

class PlayerManager
{
	/** @var Player[] */
	private array $players = [];

	public function createPlayer(NetworkSession $session, LoginData $data, LoginPacket $loginPacket) : Player
	{
		$player = new Player($session->getServer(), $session, $data, clone $loginPacket);
		$this->players[spl_object_hash($session)] = $player;

		return $player;
	}

	public function getPlayerBySession($session) : ?Player
	{
		return $this->players[spl_object_hash($session)] ?? null;
	}

	public function removePlayer($session) : void
	{
		if ($this->getPlayerBySession($session) !== null) {
			unset($this->players[spl_object_hash($session)]);
		}
	}

	/**
	 * Returns everybody who uses the given name or UUID, backends can't have two of them online.
	 *
	 * @return Player[]
	 */
	public function findByIdentity(string $name, UuidInterface $uuid) : array
	{
		$name = strtolower($name);

		return array_filter($this->all(), static fn(Player $player) => strtolower($player->getName()) === $name || $player->getUuid()->equals($uuid));
	}

	/**
	 * @return Player[]
	 */
	public function all() : array
	{
		return array_values($this->players);
	}
}
