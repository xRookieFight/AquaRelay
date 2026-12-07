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

use aquarelay\lang\TranslationFactory;
use aquarelay\network\compression\ZlibCompressor;
use aquarelay\network\encryption\EncryptionContext;
use aquarelay\network\encryption\EncryptionException;
use aquarelay\network\encryption\EncryptionUtils;
use aquarelay\network\raklib\client\ConnectionState;
use aquarelay\player\Player;
use aquarelay\utils\JWTUtils;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pocketmine\network\mcpe\protocol\ClientToServerHandshakePacket;
use pocketmine\network\mcpe\protocol\DataPacket;
use pocketmine\network\mcpe\protocol\DisconnectPacket;
use pocketmine\network\mcpe\protocol\NetworkSettingsPacket;
use pocketmine\network\mcpe\protocol\PacketPool;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\RequestNetworkSettingsPacket;
use pocketmine\network\mcpe\protocol\ServerToClientHandshakePacket;
use pocketmine\utils\Binary;
use Ramsey\Uuid\Uuid;
use function is_string;
use function strlen;

/**
 * The game side of a backend connection: login, compression and encryption. It is the same on every
 * transport, so payloads come in and go out here without any transport framing.
 */
trait BackendHandshakeTrait
{
	private Player $player;

	private ConnectionState $connState = ConnectionState::UNCONNECTED;

	/** @var DataPacket[] */
	private array $sendQueue = [];

	private bool $compressionEnabled = false;
	private ?EncryptionContext $encryptionContext = null;
	private bool $closed = false;
	private bool $kicked = false;

	abstract protected function sendGamePayload(string $payload) : void;

	public function isConnected() : bool
	{
		return !$this->closed && $this->connState === ConnectionState::LOGGED_IN;
	}

	public function sendGamePacket(DataPacket $packet) : void
	{
		if ($this->closed) {
			return;
		}
		if ($this->connState->value < ConnectionState::LOGGED_IN->value) {
			$this->sendQueue[] = $packet;
			return;
		}
		$this->encodeAndSend($packet);
	}

	private function startGameHandshake() : void
	{
		$writer = new ByteBufferWriter();
		RequestNetworkSettingsPacket::create($this->getAnnouncedProtocol())->encode($writer, $this->player->getProtocol());

		$payload = $writer->getData();

		$this->sendGamePayload(Binary::writeUnsignedVarInt(strlen($payload)) . $payload);
		$this->connState = ConnectionState::GAME_HANDSHAKE;
	}

	/**
	 * 1.26.40 clients announce the 1.26.44 protocol, and servers refuse the one we use for them internally.
	 */
	private function getAnnouncedProtocol() : int
	{
		$protocol = $this->player->getProtocol();

		return $protocol === ProtocolInfo::PROTOCOL_1_26_40 ? ProtocolInfo::PROTOCOL_1_26_44 : $protocol;
	}

	private function handleGamePayload(string $payload) : void
	{
		if ($this->connState === ConnectionState::GAME_HANDSHAKE) {
			$this->handleGameHandshake($payload);
			return;
		}

		if ($this->connState === ConnectionState::POST_LOGIN) {
			$this->handlePostLogin($payload);
			return;
		}

		$logger = $this->player->getNetworkSession()->getLogger();

		if ($this->encryptionContext !== null) {
			try {
				$payload = $this->encryptionContext->decrypt($payload);
			} catch (EncryptionException $e) {
				$logger->debug("Failed to decrypt backend packet: " . $e->getMessage());
				return;
			}
		}

		foreach (PacketBatchDecoder::decodeRaw($payload, $this->compressionEnabled) as $buffer) {
			$pk = PacketPool::getInstance()->getPacket($buffer);
			if ($pk instanceof DataPacket) {
				try {
					$pk->decode(new ByteBufferReader($buffer), $this->player->getProtocol());
				} catch (\Throwable $e) {
					$logger->debug("Could not decode backend packet, forwarding raw: " . $e->getMessage());
					$this->player->getNetworkSession()->addToSendBuffer($buffer);
					continue;
				}
				$this->dispatch($pk);

				// a transfer closes this client halfway through the batch, the rest isn't for the new backend
				if ($this->closed) {
					break;
				}
			}
		}

		$this->player->getNetworkSession()->flushGamePacketQueue();
	}

	private function handleGameHandshake(string $payload) : void
	{
		foreach (PacketBatchDecoder::decodeRaw($payload, false) as $buffer) {
			$pk = PacketPool::getInstance()->getPacket($buffer);
			if ($pk instanceof DataPacket) {
				$pk->decode(new ByteBufferReader($buffer), $this->player->getProtocol());
				if ($pk instanceof NetworkSettingsPacket) {
					$this->compressionEnabled = true;

					$this->encodeAndSend(EncryptionUtils::createSelfSignedLoginPacket(
						$this->player->getLoginData(),
						$this->getAnnouncedProtocol(),
						$this->player->getNetworkSession()->getAddress(),
						$this->player->getServer()->getConfig()->getNetworkSettings()->getForwardingSecret()
					));

					$this->connState = ConnectionState::POST_LOGIN;
					return;
				}

				$this->dispatch($pk);
			}
		}
	}

	private function dispatch(DataPacket $packet) : void
	{
		if ($packet instanceof DisconnectPacket) {
			$this->kicked = true;
		}
		$this->player->handleBackendPacket($packet);
	}

	private function handlePostLogin(string $payload) : void
	{
		$logger = $this->player->getNetworkSession()->getLogger();

		foreach (PacketBatchDecoder::decodeRaw($payload, $this->compressionEnabled) as $buffer) {
			$pk = PacketPool::getInstance()->getPacket($buffer);
			if (!($pk instanceof DataPacket)) {
				continue;
			}

			try {
				$pk->decode(new ByteBufferReader($buffer), $this->player->getProtocol());
			} catch (\Throwable $e) {
				$this->finishLogin();
				$logger->debug("Could not decode backend packet, forwarding raw: " . $e->getMessage());
				$this->player->getNetworkSession()->addToSendBuffer($buffer);
				continue;
			}

			if ($pk instanceof ServerToClientHandshakePacket && $this->connState === ConnectionState::POST_LOGIN) {
				$this->completeEncryptionHandshake($pk->jwt);
				return;
			}

			$this->finishLogin();
			$this->dispatch($pk);

			if ($this->closed) {
				break;
			}
		}

		$this->player->getNetworkSession()->flushGamePacketQueue();
	}

	private function finishLogin() : void
	{
		if ($this->connState !== ConnectionState::LOGGED_IN) {
			$this->connState = ConnectionState::LOGGED_IN;
			$this->flushSendQueue();
		}
	}

	private function completeEncryptionHandshake(string $jwt) : void
	{
		$logger = $this->player->getNetworkSession()->getLogger();

		try {
			[$header, $body] = JWTUtils::parse($jwt);
			$peerKey = $header['x5u'] ?? null;
			$salt = $body['salt'] ?? null;
			if (!is_string($peerKey) || !is_string($salt)) {
				throw new EncryptionException("ServerToClientHandshake is missing the public key or salt");
			}

			$key = EncryptionUtils::deriveSharedKey(JWTUtils::b64UrlDecode($salt), $peerKey);
			$this->encryptionContext = EncryptionContext::fakeGCM($key);

			//ClientToServerHandshake and everything after it must be encrypted.
			$this->encodeAndSend(ClientToServerHandshakePacket::create());

			$this->connState = ConnectionState::LOGGED_IN;
			$this->flushSendQueue();

			$logger->debug("Backend encryption handshake completed");
		} catch (\Throwable $e) {
			$logger->error("Backend encryption handshake failed: " . $e->getMessage());
			$this->player->disconnect(TranslationFactory::translate("proxy.backend.read_error", [Uuid::uuid4()->toString()]));
		}
	}

	private function flushSendQueue() : void
	{
		foreach ($this->sendQueue as $p) {
			$this->encodeAndSend($p);
		}
		$this->sendQueue = [];
	}

	private function encodeAndSend(DataPacket $packet) : void
	{
		$writer = new ByteBufferWriter();
		$packet->encode($writer, $this->player->getProtocol());
		$this->sendBatch($writer->getData());
	}

	private function sendBatch(string $payload) : void
	{
		if ($payload === "") return;

		$batch = Binary::writeUnsignedVarInt(strlen($payload)) . $payload;

		$finalPayload = "\x00" . ZlibCompressor::getInstance()->compress($batch);

		if ($this->encryptionContext !== null) {
			$finalPayload = $this->encryptionContext->encrypt($finalPayload);
		}

		$this->sendGamePayload($finalPayload);
	}
}
