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

namespace aquarelay\network\channel;

use aquarelay\network\handler\downstream\AbstractDownstreamPacketHandler;
use aquarelay\network\handler\upstream\AbstractUpstreamPacketHandler;
use aquarelay\network\PacketRelay;
use aquarelay\network\protocol\RewriteData;

/**
 * Keeps the filter of a connection up to date on its network thread. Batches that passed an outdated filter can still
 * be on their way, so every filter has an ID.
 */
final class FilterSync
{
	private int $id = 0;
	private ?string $key = null;

	/**
	 * @param \Closure(string) : void $send sends an encoded filter to the network thread
	 */
	public function __construct(private readonly \Closure $send) {}

	/**
	 * @param AbstractDownstreamPacketHandler|AbstractUpstreamPacketHandler|null $handler null if the main thread wants to see everything
	 */
	public function update(AbstractDownstreamPacketHandler|AbstractUpstreamPacketHandler|null $handler, RewriteData $rewriteData) : void
	{
		$key = self::createKey($handler, $rewriteData);
		if ($key === $this->key) {
			return;
		}
		$this->key = $key;
		++$this->id;
		($this->send)(GameChannel::encodeFilter($this->id, $handler !== null ? PacketRelay::createFilter($handler, $rewriteData) : null));
	}

	/**
	 * Returns whether a batch that passed the filter with the given ID would pass one for the current state as well.
	 */
	public function isCurrent(int $id, AbstractDownstreamPacketHandler|AbstractUpstreamPacketHandler|null $handler, RewriteData $rewriteData) : bool
	{
		return $handler !== null && $id === $this->id && self::createKey($handler, $rewriteData) === $this->key;
	}

	private static function createKey(AbstractDownstreamPacketHandler|AbstractUpstreamPacketHandler|null $handler, RewriteData $rewriteData) : ?string
	{
		if ($handler === null) {
			return null;
		}

		return $rewriteData->needsRewrite()
			? $handler::class . ":$rewriteData->entityId:$rewriteData->originalEntityId:$rewriteData->uniqueEntityId:$rewriteData->originalUniqueEntityId"
			: $handler::class;
	}
}
