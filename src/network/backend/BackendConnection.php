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

namespace aquarelay\network\backend;

use aquarelay\event\default\network\BackendPacketEvent;
use aquarelay\event\HandlerList;
use aquarelay\network\BackendClient;
use aquarelay\network\channel\FilterSync;
use aquarelay\network\compression\ZlibCompressor;
use aquarelay\network\encryption\EncryptionException;
use aquarelay\network\encryption\EncryptionUtils;
use aquarelay\network\handler\downstream\AbstractDownstreamPacketHandler;
use aquarelay\network\handler\downstream\DownstreamInGameHandler;
use aquarelay\network\handler\downstream\DownstreamLoginHandler;
use aquarelay\network\NetworkSession;
use aquarelay\network\PacketBatchDecoder;
use aquarelay\network\PacketHandlingException;
use aquarelay\network\PacketRelay;
use aquarelay\player\Player;
use aquarelay\server\BackendServer;
use aquarelay\utils\JWTException;
use aquarelay\utils\JWTUtils;
use pmmp\encoding\ByteBufferWriter;
use pocketmine\network\mcpe\protocol\ClientToServerHandshakePacket;
use pocketmine\network\mcpe\protocol\DataPacket;
use pocketmine\network\mcpe\protocol\DisconnectPacket;
use pocketmine\network\mcpe\protocol\NetworkSettingsPacket;
use pocketmine\network\mcpe\protocol\PacketDecodeException;
use pocketmine\network\mcpe\protocol\PlayStatusPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\RequestNetworkSettingsPacket;
use pocketmine\network\mcpe\protocol\serializer\PacketBatch;
use pocketmine\network\mcpe\protocol\ServerToClientHandshakePacket;
use pocketmine\network\mcpe\protocol\StartGamePacket;
use function count;
use function is_string;
use function iterator_to_array;
use function strlen;

/**
 * The game side of a backend connection: login, compression, encryption and batches. It is the same on every transport,
 * so payloads come in and go out here without any transport framing.
 */
final class BackendConnection implements BackendClient
{
	private const BATCH_COMPRESSION_ZLIB = "\x00";
	private const BATCH_COMPRESSION_NONE = "\xff";
	private const MAX_BATCH_SIZE = 2 * 1024 * 1024;
	private const MAX_HELD_PACKETS = 4096;

	private readonly NetworkSession $session;
	private ConnectionState $state = ConnectionState::CONNECTING;
	private AbstractDownstreamPacketHandler $handler;
	private ?int $id = null;
	private bool $compressionEnabled = false;
	private readonly FilterSync $filterSync;

	/** @var string[] */
	private array $sendBuffer = [];
	private int $sendBufferSize = 0;

	/** @var string[]|null packets that arrived while the player can't switch servers yet */
	private ?array $heldPackets = null;

	public function __construct(
		private readonly Player $player,
		private readonly BackendServer $server,
		private readonly BackendTransport $transport
	) {
		$this->session = $player->getNetworkSession();
		$this->handler = new DownstreamLoginHandler($player, $player->getServer()->getLogger(), $this);
		$this->filterSync = new FilterSync(function (string $filter) : void {
			if ($this->id !== null) {
				$this->transport->setFilter($this->id, $filter);
			}
		});
	}

	public function getServer() : BackendServer
	{
		return $this->server;
	}

	public function setHandler(AbstractDownstreamPacketHandler $handler) : void
	{
		$this->handler = $handler;
		$handler->setUp();
	}

	public function connect() : void
	{
		$this->id = $this->transport->open($this, $this->server->getAddress(), $this->server->getPort());
	}

	public function isConnected() : bool
	{
		return $this->state === ConnectionState::LOGGED_IN;
	}

	public function isClosed() : bool
	{
		return $this->state === ConnectionState::CLOSED;
	}

	public function close() : void
	{
		if ($this->isClosed()) {
			return;
		}
		$this->flush();
		$this->state = ConnectionState::CLOSED;
		$this->sendBuffer = [];
		$this->sendBufferSize = 0;
		$this->heldPackets = null;
		if ($this->id !== null) {
			$this->transport->close($this->id);
		}
	}

	public function sendGamePacket(DataPacket $packet) : void
	{
		$this->sendRaw($this->encode($packet));
	}

	/**
	 * Sends an encoded packet.
	 */
	public function sendRaw(string $buffer) : void
	{
		if ($this->isClosed()) {
			return;
		}
		$this->sendBuffer[] = $buffer;
		$this->sendBufferSize += strlen($buffer);
		if (!$this->session->isBatching() || $this->sendBufferSize >= self::MAX_BATCH_SIZE) {
			$this->flush();
		}
	}

	/**
	 * Sends the queued packets in one batch, as soon as the login is done.
	 *
	 * @param string[]|null $batch   packets of a batch from the client
	 * @param string        $payload the same batch as the client sent it, it is reused if nothing in it has changed
	 */
	public function flush(?array $batch = null, string $payload = '') : void
	{
		if ($this->sendBuffer === [] || !$this->isConnected()) {
			return;
		}
		$packets = $this->sendBuffer;
		$this->sendBuffer = [];
		$this->sendBufferSize = 0;

		if ($packets === $batch && $this->compressionEnabled && self::isReusableCompressedBatch($payload)) {
			$this->sendPayload($payload);
		} else {
			$this->sendBatch($packets);
		}
	}

	public function onOpen() : void
	{
		$this->state = ConnectionState::NETWORK_SETTINGS;
		$this->sendBatch([$this->encode(RequestNetworkSettingsPacket::create($this->getAnnouncedProtocol()))]);
	}

	public function onPayload(string $payload) : void
	{
		if ($this->isClosed()) {
			return;
		}

		$this->session->batch(function () use ($payload) : void {
			try {
				$packets = iterator_to_array(PacketBatchDecoder::decodeRaw($payload, $this->compressionEnabled), false);

				foreach ($packets as $packet) {
					$this->handlePacket($packet);
					if ($this->isClosed()) {
						break;
					}
				}
			} catch (PacketHandlingException | PacketDecodeException | EncryptionException $e) {
				$this->player->onBackendLost($this, 'Bad packet: ' . $e->getMessage());

				return;
			} catch (\Throwable $e) {
				$this->session->getLogger()->logException($e);
				$this->player->onBackendLost($this, 'Internal error');

				return;
			}

			$this->flush();

			if ($this->compressionEnabled && !$this->isClosed() && self::isReusableCompressedBatch($payload)) {
				$this->session->flushGamePacketQueue($packets, $payload);
			}
			$this->filterSync->update($this->getFilteredHandler(), $this->player->getRewriteData());
		});
	}

	/**
	 * Handles a batch that can go to the client the way it is, unless something has changed since it was filtered.
	 */
	public function onPassedPayload(string $payload, int $filterId) : void
	{
		if (
			!$this->filterSync->isCurrent($filterId, $this->getFilteredHandler(), $this->player->getRewriteData())
			|| !$this->session->relayBatch($payload)
		) {
			$this->onPayload($payload);
		}
	}

	/**
	 * Returns null if every packet has to be looked at.
	 */
	private function getFilteredHandler() : ?DownstreamInGameHandler
	{
		return $this->handler instanceof DownstreamInGameHandler
			&& $this->isConnected()
			&& $this->compressionEnabled
			&& $this->heldPackets === null
			&& !HandlerList::hasHandlers(BackendPacketEvent::class) ? $this->handler : null;
	}

	/**
	 * Sends a batch from the client as it is. Returns false if that is not possible.
	 */
	public function relayBatch(string $payload) : bool
	{
		if (!$this->isConnected() || !$this->compressionEnabled) {
			return false;
		}
		$this->flush();
		$this->sendPayload($payload);

		return true;
	}

	public function onClose(string $reason) : void
	{
		if (!$this->isClosed()) {
			$this->state = ConnectionState::CLOSED;
			$this->player->onBackendLost($this, $reason);
		}
	}

	/**
	 * Handles packets which have been held back.
	 *
	 * @param string[] $packets
	 */
	public function replay(array $packets) : void
	{
		$this->session->batch(function () use ($packets) : void {
			try {
				foreach ($packets as $packet) {
					if ($this->isClosed()) {
						return;
					}
					$this->relay($packet);
				}
			} catch (PacketHandlingException | PacketDecodeException $e) {
				// the client triggers this, but it is not to blame
				$this->player->onBackendLost($this, 'Bad packet: ' . $e->getMessage());
			}
		});
	}

	/**
	 * Goes on with the login if it had to wait for the player.
	 */
	public function resume() : void
	{
		$packets = $this->heldPackets ?? [];
		$this->heldPackets = null;
		$this->replay($packets);
	}

	private function handlePacket(string $buffer) : void
	{
		if ($this->heldPackets !== null) {
			if (count($this->heldPackets) >= self::MAX_HELD_PACKETS) {
				$this->player->onBackendLost($this, 'Too many buffered packets while waiting to switch');

				return;
			}
			$this->heldPackets[] = $buffer;

			return;
		}

		$id = PacketRelay::readId($buffer);

		if ($this->state === ConnectionState::NETWORK_SETTINGS) {
			if ($id === NetworkSettingsPacket::NETWORK_ID) {
				$this->compressionEnabled = true;
				$this->sendBatch([$this->encode(EncryptionUtils::createSelfSignedLoginPacket(
					$this->player->getLoginData(),
					$this->getAnnouncedProtocol(),
					$this->session->getAddress(),
					$this->player->getServer()->getConfig()->getNetworkSettings()->getForwardingSecret()
				))]);
				$this->state = ConnectionState::LOGIN_SENT;

				return;
			}
			if ($id !== DisconnectPacket::NETWORK_ID && $id !== PlayStatusPacket::NETWORK_ID) {
				return;
			}
		}

		if ($this->state === ConnectionState::LOGIN_SENT) {
			if ($id === ServerToClientHandshakePacket::NETWORK_ID) {
				$packet = PacketRelay::decode($buffer, $this->player->getProtocol());
				if ($packet instanceof ServerToClientHandshakePacket) {
					$this->startEncryption($packet->jwt);
				}
				$this->state = ConnectionState::LOGGED_IN;

				return;
			}
			$this->state = ConnectionState::LOGGED_IN;
		}

		if ($id === StartGamePacket::NETWORK_ID && !$this->player->canSwitchServer()) {
			$this->heldPackets = [$buffer];

			return;
		}
		$this->relay($buffer);
	}

	private function relay(string $buffer) : void
	{
		$id = PacketRelay::readId($buffer);
		if ($this->handler->interceptRaw($buffer, $id)) {
			return;
		}

		try {
			$forward = PacketRelay::toClient($buffer, $this->handler, $this->player->getProtocol(), $this->player->getRewriteData(), $this->server);
		} catch (PacketHandlingException | PacketDecodeException $e) {
			throw $e;
		} catch (\Throwable $e) {
			// a bug of ours, one lost packet is better than a lost player
			$this->session->getLogger()->logException($e);

			return;
		}
		if ($forward !== null && !$this->isClosed()) {
			$this->session->addToSendBuffer($forward);
		}
	}

	private static function isReusableCompressedBatch(string $payload) : bool
	{
		return $payload !== '' && ($payload[0] === self::BATCH_COMPRESSION_ZLIB || $payload[0] === self::BATCH_COMPRESSION_NONE);
	}

	/**
	 * @throws EncryptionException
	 */
	private function startEncryption(string $jwt) : void
	{
		if ($this->transport->encryptsGamePackets()) {
			try {
				[$header, $body] = JWTUtils::parse($jwt);
				$peerKey = $header['x5u'] ?? null;
				$salt = $body['salt'] ?? null;
				if (!is_string($peerKey) || !is_string($salt)) {
					throw new EncryptionException('ServerToClientHandshake is missing the public key or salt');
				}
				$key = EncryptionUtils::deriveSharedKey(JWTUtils::b64UrlDecode($salt), $peerKey);
			} catch (JWTException $e) {
				throw new EncryptionException($e->getMessage(), 0, $e);
			}

			// this packet and everything after it must be encrypted
			if ($this->id !== null) {
				$this->transport->enableEncryption($this->id, $key);
			}
		}
		$this->sendBatch([$this->encode(ClientToServerHandshakePacket::create())]);
	}

	/**
	 * 1.26.40 clients announce the 1.26.44 protocol, and servers refuse the one we use for them internally.
	 */
	private function getAnnouncedProtocol() : int
	{
		$protocol = $this->player->getProtocol();

		return $protocol === ProtocolInfo::PROTOCOL_1_26_40 ? ProtocolInfo::PROTOCOL_1_26_44 : $protocol;
	}

	private function encode(DataPacket $packet) : string
	{
		$writer = new ByteBufferWriter();
		$packet->encode($writer, $this->player->getProtocol());

		return $writer->getData();
	}

	/**
	 * @param string[] $packets
	 */
	private function sendBatch(array $packets) : void
	{
		$writer = new ByteBufferWriter();
		PacketBatch::encodeRaw($writer, $packets);
		$batch = $writer->getData();

		$this->sendPayload($this->compressionEnabled ? "\x00" . ZlibCompressor::getInstance()->compress($batch) : $batch);
	}

	private function sendPayload(string $payload) : void
	{
		if ($this->id !== null) {
			$this->transport->send($this->id, $payload);
		}
	}
}
