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

use aquarelay\event\default\player\PlayerQuitEvent;
use aquarelay\form\Form;
use aquarelay\lang\TranslationFactory;
use aquarelay\network\compression\ZlibCompressor;
use aquarelay\network\encryption\EncryptionContext;
use aquarelay\network\encryption\EncryptionException;
use aquarelay\network\encryption\EncryptionUtils;
use aquarelay\network\handler\upstream\AbstractUpstreamPacketHandler;
use aquarelay\network\handler\upstream\UpstreamHandshakeHandler;
use aquarelay\network\handler\upstream\UpstreamLoginHandler;
use aquarelay\network\handler\upstream\UpstreamPreLoginHandler;
use aquarelay\network\handler\upstream\UpstreamResourcePackHandler;
use aquarelay\network\nethernet\client\BackendNetherClient;
use aquarelay\network\raklib\client\BackendRakClient;
use aquarelay\player\Player;
use aquarelay\ProxyServer;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pocketmine\network\mcpe\protocol\ClientboundCloseFormPacket;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\DataPacket;
use pocketmine\network\mcpe\protocol\DisconnectPacket;
use pocketmine\network\mcpe\protocol\ModalFormRequestPacket;
use pocketmine\network\mcpe\protocol\PacketDecodeException;
use pocketmine\network\mcpe\protocol\PacketPool;
use pocketmine\network\mcpe\protocol\PlayStatusPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\serializer\PacketBatch;
use pocketmine\network\mcpe\protocol\ServerboundPacket;
use pocketmine\network\mcpe\protocol\ServerToClientHandshakePacket;
use pocketmine\network\mcpe\protocol\SetTitlePacket;
use pocketmine\network\mcpe\protocol\TextPacket;
use pocketmine\network\mcpe\protocol\ToastRequestPacket;
use raklib\generic\DisconnectReason;
use raklib\utils\InternetAddress;
use function count;
use function json_encode;
use function microtime;
use function random_bytes;
use const JSON_THROW_ON_ERROR;

class NetworkSession
{
	private const BATCH_COMPRESSION_NONE = "\xff";
	private const BATCH_COMPRESSION_ZLIB = "\x00";
	private const CLOSE_DELAY_TICKS = 20;
	/** @var string[] */
	private array $sendBuffer = [];
	private ?bool $enableCompression = null;
	private ?EncryptionContext $encryptionContext = null;
	private ?int $protocolId = null;
	private string $username = "";
	private int $ping = -1;
	private bool $connected = true;
	private bool $closing = false;
	private bool $isLoggedIn = false;
	private ?AbstractUpstreamPacketHandler $handler;
	private ?Player $player = null;
	private \PrefixedLogger $logger;
	private readonly float $connectTime;
	private readonly ?PacketRateLimiter $rateLimiter;

	public function __construct(
		private readonly ProxyServer           $server,
		private readonly NetworkSessionManager $manager,
		private readonly PacketPool            $packetPool,
		private readonly PacketSender          $sender,
		private readonly string                $ip,
		private readonly int                   $port,
		private readonly int                   $sessionId,
		private readonly TransportType         $transportType = TransportType::RAKNET,
		private readonly ?string               $authenticatedPublicKey = null
	) {
		$this->connectTime = microtime(true);
		$packetLimit = $this->server->getConfig()->getNetworkSettings()->getMaxPacketsPerSecond();
		$this->rateLimiter = $packetLimit > 0 ? new PacketRateLimiter($packetLimit, $this->connectTime) : null;

		$this->manager->add($this);
		$this->logger =new \PrefixedLogger($this->server->getLogger(), "NetworkSession: " . $this->getDisplayName());
		$this->setHandler(new UpstreamPreLoginHandler($this, $this->server->getLogger()));
	}

	public function getDisplayName() : string
	{
		return $this->username !== '' ? $this->username : "$this->ip:$this->port";
	}

	public function getServer() : ProxyServer
	{
		return $this->server;
	}

	public function getAddress() : string
	{
		return $this->ip;
	}

	public function getPort() : int
	{
		return $this->port;
	}

	public function getSessionId() : int
	{
		return $this->sessionId;
	}

	public function getConnectTime() : float
	{
		return $this->connectTime;
	}

	public function getTransportType() : TransportType
	{
		return $this->transportType;
	}

	public function isNetherNet() : bool
	{
		return $this->transportType === TransportType::NETHERNET;
	}

	/**
	 * Returns the key the client proved to own while connecting, base64 encoded. It is always null on RakNet.
	 */
	public function getAuthenticatedPublicKey() : ?string
	{
		return $this->authenticatedPublicKey;
	}

	/**
	 * Expects the batch without the RakNet game packet ID.
	 */
	public function handleEncodedPacket(string $payload) : void
	{
		if (!$this->connected || $this->handler === null) {
			return;
		}

		$this->guard(function () use ($payload) : void {
			if ($this->encryptionContext !== null) {
				$payload = $this->encryptionContext->decrypt($payload);
			}
			foreach (PacketBatchDecoder::decodeRaw($payload, $this->enableCompression !== null) as $buffer) {
				if ($this->rateLimiter?->consume(microtime(true)) === false) {
					throw new PacketHandlingException('Too many packets');
				}
				$this->processSinglePacket($buffer);
			}
		});
	}

	/**
	 * Runs something on behalf of the player, and drops only them if it fails.
	 *
	 * @param \Closure() : void $action
	 */
	public function guard(\Closure $action) : void
	{
		if ($this->closing || !$this->connected) {
			return;
		}

		try {
			$action();
		} catch (PacketHandlingException | PacketDecodeException | EncryptionException $e) {
			$this->logger->error("Bad packet: " . $e->getMessage());
			$this->disconnect(TranslationFactory::translate('session.login.corrupt_packet'), "Bad packet");
		} catch (\Throwable $e) {
			$this->logger->logException($e);
			$this->disconnect(TranslationFactory::translate('session.login.corrupt_packet'), "Internal error");
		}
	}

	/**
	 * @param TransportType|null $transport null picks the one that fits the version of the player
	 */
	public function connectBackendTo(string $ip, int $port, ?TransportType $transport = null) : void
	{
		$player = $this->player;
		if ($player === null) return;

		$transport ??= TransportType::fromProtocol($this->getProtocolId());

		$this->getLogger()->debug("Connecting to $ip:$port over $transport->value...");

		$player->getDownstream()?->close();

		$backend = match ($transport) {
			TransportType::RAKNET => new BackendRakClient(new InternetAddress($ip, $port, 4), $player),
			TransportType::NETHERNET => new BackendNetherClient($ip, $port, $this->server->getNetherNetClientManager(), $player)
		};

		$player->setDownstream($backend);
		$player->sendCacheStatus();

		$backend->connect();
	}

	public function setProtocolId(int $protocolId) : void
	{
		$this->protocolId = $protocolId;
	}

	public function getProtocolId() : int
	{
		return $this->protocolId ?? ProtocolInfo::CURRENT_PROTOCOL;
	}

	public function sendDataPacket(ClientboundPacket $packet, bool $immediate = true) : void
	{
		$writer = new ByteBufferWriter();

		$packet->encode($writer, $this->getProtocolId());
		$payload = $writer->getData();

		$this->addToSendBuffer($payload);

		if ($immediate) {
			$this->flushGamePacketQueue();
		}
	}

	public function flushGamePacketQueue() : void
	{
		if (count($this->sendBuffer) > 0) {
			$stream = new ByteBufferWriter();
			PacketBatch::encodeRaw($stream, $this->sendBuffer);
			$batchData = $stream->getData();
			$this->sendBuffer = [];

			if ($this->enableCompression === null) {
				$finalPayload = $batchData;
			} else {
				$finalPayload = $this->enableCompression ? self::BATCH_COMPRESSION_ZLIB . ZlibCompressor::getInstance()->compress($batchData) : self::BATCH_COMPRESSION_NONE . $batchData;
			}

			try {
				$this->sendEncoded($finalPayload);
			} catch (\Throwable $e) {
				$this->logger->error("Failed to send encoded packet: " . $e->getMessage());
			}
		}
	}

	public function sendEncoded(string $payload) : void
	{
		$this->sender->sendRawPacket($this->encryptionContext !== null ? $this->encryptionContext->encrypt($payload) : $payload);
	}

	public function enableCompression() : void
	{
		$this->enableCompression = true;
	}

	public function addToSendBuffer(string $buffer) : void
	{
		$this->sendBuffer[] = $buffer;
	}

	/**
	 * Kicks the player. They are gone from the proxy and the backend right away, only the connection stays open for
	 * a moment so that they can read the reason.
	 *
	 * @param string|null $logReason what the log says, if it should be something else than the player sees
	 */
	public function disconnect(string $reason, ?string $logReason = null) : void
	{
		if ($this->closing || !$this->connected) {
			return;
		}
		$this->sendDataPacket(DisconnectPacket::create(DisconnectReason::CLIENT_DISCONNECT, $reason, ''));
		$this->closeLater($logReason ?? $reason);
		$this->removePlayer();
	}

	/**
	 * Drops the connection right away. Packets which are still on their way may not arrive.
	 */
	public function close(string $reason) : void
	{
		if ($this->connected) {
			$this->sender->close();
			$this->onDisconnect($reason);
		}
	}

	/**
	 * Ignores everything the client sends from now on, and drops the connection once it had time to
	 * receive the last packet.
	 */
	public function closeLater(string $reason) : void
	{
		if ($this->closing) {
			return;
		}
		$this->closing = true;
		$this->setHandler(null);
		$this->server->getScheduler()->scheduleDelayed(fn() => $this->close($reason), self::CLOSE_DELAY_TICKS);
	}

	/**
	 * @param int $status one of the PlayStatusPacket::LOGIN_FAILED_* constants
	 */
	public function rejectLogin(int $status, string $reason) : void
	{
		$this->logger->info("Login rejected: $reason");
		$this->sendDataPacket(PlayStatusPacket::create($status));
		$this->closeLater($reason);
	}

	public function onNetworkSettingsSuccess() : void
	{
		$this->setHandler(new UpstreamLoginHandler($this, $this->server->getLogger()));
	}

	/**
	 * Everything after the handshake packet is encrypted, in both directions.
	 *
	 * @param string $clientKey base64 encoded key the client signed its login with
	 * @throws EncryptionException
	 */
	public function startEncryption(string $clientKey) : void
	{
		$salt = random_bytes(16);
		$key = EncryptionUtils::deriveSharedKey($salt, $clientKey);

		$this->sendDataPacket(ServerToClientHandshakePacket::create(EncryptionUtils::createHandshakeJwt($salt)));
		$this->encryptionContext = EncryptionContext::fakeGCM($key);
		$this->setHandler(new UpstreamHandshakeHandler($this, $this->server->getLogger()));
	}

	public function onClientLoginSuccess() : void
	{
		$this->manager->markLoginReceived($this);
		$this->getLogger()->debug('Login handled. Starting Resource Pack sequence...');

		$this->sendDataPacket(PlayStatusPacket::create(PlayStatusPacket::LOGIN_SUCCESS));

		$packManager = $this->server->getResourcePackManager();
		if ($packManager->isEnabled()) {
			$this->sendDataPacket($packManager->getPacksInfoPacket(), true);
		} else {
			$this->sendDataPacket($packManager->buildEmptyStackPacket(), true);
		}

		$this->setHandler(new UpstreamResourcePackHandler($this, $this->server->getLogger()));
	}

	public function setPlayer(Player $player) : void
	{
		$this->player = $player;
	}

	public function getPlayer() : ?Player
	{
		return $this->player;
	}

	public function getPing() : int
	{
		return $this->ping;
	}

	public function getUsername() : string
	{
		return $this->username;
	}

	public function setUsername(string $name) : void
	{
		$this->username = $name;
	}

	public function setPing(int $ping) : void
	{
		$this->ping = $ping;
	}

	public function onFormSent(int $id, Form $form) : void {
		$this->sendDataPacket(ModalFormRequestPacket::create($id, json_encode($form, JSON_THROW_ON_ERROR)));
	}

	public function onCloseAllForms() : void{
		$this->sendDataPacket(ClientboundCloseFormPacket::create());
	}

	public function isConnected() : bool
	{
		return $this->connected;
	}

	public function isLoggedIn() : bool
	{
		return $this->isLoggedIn;
	}

	public function setHandler(?AbstractUpstreamPacketHandler $handler) : void
	{
		if ($this->connected) {
			$this->handler = $handler;
			$this->handler?->setUp();
		}
	}

	public function onMessage(string $message) : void
	{
		$this->sendDataPacket(TextPacket::raw($message));
	}

	public function onJukeboxPopup(string $message) : void
	{
		$this->sendDataPacket(TextPacket::jukeboxPopup($message));
	}

	public function onPopup(string $message) : void
	{
		$this->sendDataPacket(TextPacket::popup($message));
	}

	public function onTip(string $message) : void
	{
		$this->sendDataPacket(TextPacket::tip($message));
	}

	public function onTitle(string $title) : void
	{
		$this->sendDataPacket(SetTitlePacket::title($title));
	}

	public function onSubTitle(string $subtitle) : void
	{
		$this->sendDataPacket(SetTitlePacket::subtitle($subtitle));
	}

	public function onActionBar(string $actionBar) : void
	{
		$this->sendDataPacket(SetTitlePacket::actionBarMessage($actionBar));
	}

	public function onTitleDuration(int $fadeIn, int $stay, int $fadeOut) : void
	{
		$this->sendDataPacket(SetTitlePacket::setAnimationTimes($fadeIn, $stay, $fadeOut));
	}

	public function onToastNotification(string $title, string $body) : void
	{
		$this->sendDataPacket(ToastRequestPacket::create($title, $body));
	}

	private function processSinglePacket(string $buffer) : void
	{
		$handler = $this->handler;
		if ($handler === null) {
			return;
		}

		$packet = $this->packetPool->getPacket($buffer);
		// clients have no business sending packets only a server may send, such as a transfer
		if (!$packet instanceof DataPacket || !$packet instanceof ServerboundPacket) {
			return;
		}
		$packet->decode(new ByteBufferReader($buffer), $this->getProtocolId());

		// the handler is gone if it rejected the player
		if (!$packet->handle($handler) && $this->handler !== null && $this->handler->shouldForwardUnhandled()) {
			$this->player?->sendToBackend($packet);
		}
	}

	public function onDisconnect(string $reason) : void
	{
		if (!$this->connected) {
			return;
		}
		$this->connected = false;
		$this->logger->info("Session disconnected: $reason");

		$this->removePlayer();
		$this->manager->remove($this);
	}

	private function removePlayer() : void
	{
		$player = $this->server->getPlayerManager()->getPlayerBySession($this);
		if ($player === null) {
			return;
		}
		$this->server->getPlayerManager()->removePlayer($this);

		$event = new PlayerQuitEvent($player);
		$event->call();

		$player->getDownstream()?->disconnect();
	}

	public function getLogger() : \PrefixedLogger
	{
		return $this->logger;
	}
}
