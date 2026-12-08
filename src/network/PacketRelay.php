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

use aquarelay\event\default\network\BackendPacketEvent;
use aquarelay\event\default\network\ClientPacketEvent;
use aquarelay\event\HandlerList;
use aquarelay\network\channel\BatchFilter;
use aquarelay\network\handler\downstream\AbstractDownstreamPacketHandler;
use aquarelay\network\handler\upstream\AbstractUpstreamPacketHandler;
use aquarelay\network\protocol\EntityIdRewriter;
use aquarelay\network\protocol\RewriteData;
use aquarelay\server\BackendServer;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pmmp\encoding\DataDecodeException;
use pmmp\encoding\VarInt;
use pocketmine\network\mcpe\protocol\DataPacket;
use pocketmine\network\mcpe\protocol\PacketDecodeException;
use pocketmine\network\mcpe\protocol\PacketHandlerDefaultImplTrait;
use pocketmine\network\mcpe\protocol\PacketPool;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\ServerboundPacket;
use function is_subclass_of;
use function str_starts_with;

/**
 * Passes packets through a handler. Decoding is expensive, so only packets somebody is interested in get decoded, all
 * the others are forwarded the way they came.
 */
final class PacketRelay
{
	/** @var array<class-string, array<int, true>> IDs of the packets a handler class cares about */
	private static array $handledIds = [];

	/** @var array<int, bool> */
	private static array $serverbound = [];

	/** @var array<class-string, array<int, array<int, int>>> by handler class and whether IDs are rewritten */
	private static array $filterRules = [];

	private function __construct() {}

	/**
	 * Returns what has to be forwarded to the client, or null if there is nothing left to do.
	 */
	public static function toClient(
		string $buffer,
		AbstractDownstreamPacketHandler $handler,
		int $protocolId,
		?RewriteData $rewriteData = null,
		?BackendServer $server = null
	) : ?string {
		$id = self::readId($buffer);
		$decoded = null;
		$modified = false;

		if ($server !== null && HandlerList::hasHandlers(BackendPacketEvent::class)) {
			$event = new BackendPacketEvent($handler->getPlayer(), $server, $id, $buffer, $protocolId);
			$event->call();
			if ($event->isCancelled()) {
				return null;
			}
			if ($event->isPacketModified()) {
				$decoded = $event->getDecodedPacket();
				if ($decoded !== null) {
					$id = $decoded::NETWORK_ID;
					$modified = true;
				}
			} elseif ($event->isRawBufferModified()) {
				$buffer = $event->getRawBuffer();
				$id = self::readId($buffer);
			} else {
				$decoded = $event->getDecodedPacket();
			}
		}

		$needsHandler = isset(self::getHandledIds($handler)[$id]);
		$needsRewrite = $rewriteData !== null && $rewriteData->needsRewrite() && EntityIdRewriter::canRewrite($id);

		if (!$needsHandler && !$needsRewrite) {
			if (!$handler->shouldForwardUnhandled()) {
				return null;
			}

			return ($modified && $decoded !== null) ? self::encode($decoded, $protocolId) : $buffer;
		}

		if ($needsRewrite && !$needsHandler && $decoded === null && $handler->shouldForwardUnhandled()) {
			$rewritten = EntityIdRewriter::rewriteRaw($buffer, $id, $rewriteData);
			if ($rewritten !== null) {
				return $rewritten;
			}
		}

		if ($decoded !== null) {
			$packet = $decoded;
		} else {
			try {
				$packet = self::decode($buffer, $protocolId);
			} catch (PacketDecodeException $e) {
				if (!$handler->shouldForwardUnhandled()) {
					throw $e;
				}
				$handler->getPlayer()->getNetworkSession()->getLogger()->debug('Could not decode backend packet, forwarding raw: ' . $e->getMessage());

				return $buffer;
			}
		}

		if ($needsRewrite) {
			$rewritten = EntityIdRewriter::rewrite($packet, $rewriteData, $protocolId);
			if ($rewritten !== null) {
				$packet = $rewritten;
				$modified = true;
			}
		}

		if ($needsHandler) {
			if ($packet->handle($handler)) {
				return null;
			}
		} elseif (!$handler->shouldForwardUnhandled()) {
			return null;
		}

		return $modified ? self::encode($packet, $protocolId) : $buffer;
	}

	/**
	 * Returns what has to be forwarded to the backend, or null if there is nothing left to do.
	 *
	 * @throws PacketDecodeException if the client sent garbage
	 */
	public static function toBackend(
		string $buffer,
		AbstractUpstreamPacketHandler $handler,
		int $protocolId,
		?RewriteData $rewriteData = null,
		?NetworkSession $session = null
	) : ?string {
		$id = self::readId($buffer);
		// clients have no business sending packets only a server may send, such as a transfer
		if (!self::isServerbound($id)) {
			return null;
		}

		$decoded = null;
		$modified = false;

		if ($session !== null && HandlerList::hasHandlers(ClientPacketEvent::class)) {
			$event = new ClientPacketEvent($session, $id, $buffer, $protocolId);
			$event->call();
			if ($event->isCancelled()) {
				return null;
			}
			if ($event->isPacketModified()) {
				$decoded = $event->getDecodedPacket();
				if ($decoded !== null) {
					$id = $decoded::NETWORK_ID;
					if (!self::isServerbound($id)) {
						return null;
					}
					$modified = true;
				}
			} elseif ($event->isRawBufferModified()) {
				$buffer = $event->getRawBuffer();
				$id = self::readId($buffer);
				if (!self::isServerbound($id)) {
					return null;
				}
			} else {
				$decoded = $event->getDecodedPacket();
			}
		}

		$needsHandler = isset(self::getHandledIds($handler)[$id]);
		$needsRewrite = $rewriteData !== null && $rewriteData->needsRewrite() && EntityIdRewriter::canRewrite($id);

		if (!$needsHandler && !$needsRewrite) {
			if (!$handler->shouldForwardUnhandled()) {
				return null;
			}

			return ($modified && $decoded !== null) ? self::encode($decoded, $protocolId) : $buffer;
		}

		if ($needsRewrite && !$needsHandler && $decoded === null && $handler->shouldForwardUnhandled()) {
			$rewritten = EntityIdRewriter::rewriteRaw($buffer, $id, $rewriteData);
			if ($rewritten !== null) {
				return $rewritten;
			}
		}

		$packet = $decoded ?? self::decode($buffer, $protocolId);
		if ($needsHandler && $packet->handle($handler)) {
			return null;
		}

		if (!$handler->shouldForwardUnhandled()) {
			return null;
		}

		if ($needsRewrite) {
			$rewritten = EntityIdRewriter::rewrite($packet, $rewriteData, $protocolId);
			if ($rewritten !== null) {
				$packet = $rewritten;
				$modified = true;
			}
		}

		return $modified ? self::encode($packet, $protocolId) : $buffer;
	}

	/**
	 * Returns a filter that only lets batches pass if toClient() or toBackend() would not change anything in them. Events
	 * are not considered.
	 */
	public static function createFilter(AbstractDownstreamPacketHandler|AbstractUpstreamPacketHandler $handler, RewriteData $rewriteData) : BatchFilter
	{
		$toBackend = $handler instanceof AbstractUpstreamPacketHandler;
		$needsRewrite = $rewriteData->needsRewrite();
		$defaultRule = $toBackend ? BatchFilter::STOP : BatchFilter::PASS;

		if (!isset(self::$filterRules[$handler::class][(int) $needsRewrite])) {
			$handledIds = self::getHandledIds($handler);
			$rules = [];
			for ($id = 0; $id <= DataPacket::PID_MASK; ++$id) {
				$rule = match (true) {
					isset($handledIds[$id]), $toBackend && !self::isServerbound($id) => BatchFilter::STOP,
					!$needsRewrite, !EntityIdRewriter::canRewrite($id) => BatchFilter::PASS,
					EntityIdRewriter::startsWithRuntimeId($id) => BatchFilter::CHECK_RUNTIME_ID,
					$id === PlayerAuthInputPacket::NETWORK_ID => BatchFilter::CHECK_RAW,
					default => BatchFilter::STOP
				};
				if ($rule !== $defaultRule) {
					$rules[$id] = $rule;
				}
			}
			self::$filterRules[$handler::class][(int) $needsRewrite] = $rules;
		}

		$ids = new RewriteData();
		$ids->entityId = $rewriteData->entityId;
		$ids->originalEntityId = $rewriteData->originalEntityId;
		$ids->uniqueEntityId = $rewriteData->uniqueEntityId;
		$ids->originalUniqueEntityId = $rewriteData->originalUniqueEntityId;

		return new BatchFilter(self::$filterRules[$handler::class][(int) $needsRewrite], $defaultRule, $ids);
	}

	/**
	 * @throws PacketDecodeException
	 */
	public static function readId(string $buffer) : int
	{
		try {
			return VarInt::unpackUnsignedInt($buffer) & DataPacket::PID_MASK;
		} catch (DataDecodeException $e) {
			throw PacketDecodeException::wrap($e, 'Invalid packet header');
		}
	}

	/**
	 * @throws PacketDecodeException
	 */
	public static function decode(string $buffer, int $protocolId) : DataPacket
	{
		$packet = PacketPool::getInstance()->getPacketById(self::readId($buffer));
		if (!$packet instanceof DataPacket) {
			throw new PacketDecodeException('Unknown packet');
		}

		try {
			$packet->decode(new ByteBufferReader($buffer), $protocolId);
		} catch (PacketDecodeException $e) {
			throw $e;
		} catch (\Throwable $e) {
			// enums and such throw whatever they like
			throw new PacketDecodeException($packet->getName() . ': ' . $e->getMessage(), 0, $e);
		}

		return $packet;
	}

	public static function encode(DataPacket $packet, int $protocolId) : string
	{
		$writer = new ByteBufferWriter();
		$packet->encode($writer, $protocolId);

		return $writer->getData();
	}

	private static function isServerbound(int $id) : bool
	{
		return self::$serverbound[$id] ??= PacketPool::getInstance()->getPacketById($id) instanceof ServerboundPacket;
	}

	/**
	 * Every handler method that doesn't come from the library's default implementation counts.
	 *
	 * @return array<int, true>
	 */
	private static function getHandledIds(AbstractDownstreamPacketHandler|AbstractUpstreamPacketHandler $handler) : array
	{
		if (isset(self::$handledIds[$handler::class])) {
			return self::$handledIds[$handler::class];
		}

		$defaults = (new \ReflectionClass(PacketHandlerDefaultImplTrait::class))->getFileName();
		$ids = [];
		foreach ((new \ReflectionClass($handler))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
			if (!str_starts_with($method->getName(), 'handle') || $method->getFileName() === $defaults) {
				continue;
			}
			$type = ($method->getParameters()[0] ?? null)?->getType();
			$class = $type instanceof \ReflectionNamedType ? $type->getName() : '';
			if (is_subclass_of($class, DataPacket::class)) {
				$ids[$class::NETWORK_ID] = true;
			}
		}

		return self::$handledIds[$handler::class] = $ids;
	}
}
