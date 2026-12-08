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

use aquarelay\command\sender\CommandSender;
use aquarelay\event\default\player\PlayerBackendDisconnectEvent;
use aquarelay\event\default\player\PlayerServerTransferEvent;
use aquarelay\event\default\player\PlayerTransferredEvent;
use aquarelay\form\Form;
use aquarelay\form\FormValidationException;
use aquarelay\lang\TranslationFactory;
use aquarelay\network\backend\BackendConnection;
use aquarelay\network\backend\DisconnectClassifier;
use aquarelay\network\backend\FallbackTracker;
use aquarelay\network\backend\RetryPolicy;
use aquarelay\network\BackendClient;
use aquarelay\network\handler\downstream\AbstractDownstreamPacketHandler;
use aquarelay\network\NetworkSession;
use aquarelay\network\protocol\RewriteData;
use aquarelay\network\TransportType;
use aquarelay\permission\PermissionHolder;
use aquarelay\ProxyServer;
use aquarelay\server\BackendServer;
use aquarelay\server\ServerException;
use aquarelay\utils\LoginData;
use aquarelay\utils\Utils;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\ClientCacheStatusPacket;
use pocketmine\network\mcpe\protocol\DataPacket;
use pocketmine\network\mcpe\protocol\DisconnectPacket;
use pocketmine\network\mcpe\protocol\LoginPacket;
use pocketmine\network\mcpe\protocol\RequestChunkRadiusPacket;
use Ramsey\Uuid\UuidInterface;
use function get_class;
use function microtime;
use function trim;

class Player implements CommandSender, PermissionHolder
{
	public ?int $backendRuntimeId = null;
	protected UuidInterface $uuid;
	protected string $xuid = '';
	private ?BackendClient $downstreamConnection = null;
	private ?BackendConnection $pendingConnection = null;
	private bool $pendingIsTransfer = false;
	private int $pendingAttemptToken = 0;
	private int $pendingAttemptsMade = 0;
	private ?BackendServer $pendingTargetServer = null;
	private ?BackendServer $backendServer = null;
	private ?BackendServer $previousBackendServer = null;
	private ?AbstractDownstreamPacketHandler $handler = null;
	protected int $formIdCounter = 0;
	private ?ClientCacheStatusPacket $cacheStatusPacket = null;
	/** @var Form[] */
	protected array $forms = [];

	private RewriteData $rewriteData;
	private FallbackTracker $fallbackTracker;
	private bool $hasJoined = false;
	private int $requestedChunkRadius = 8;
	private int $requestedMaxChunkRadius = 8;

	/** @var int[] */
	private array $entities = [];
	/** @var int[] */
	private array $bossbars = [];
	/** @var string[] */
	private array $playerList = [];
	/** @var string[] */
	private array $scoreboards = [];

	public function __construct(
		private readonly ProxyServer $proxyServer,
		private readonly NetworkSession $upstreamSession,
		private readonly LoginData $loginData,
		private readonly LoginPacket $loginPacket
	) {
		$this->xuid = $loginData->xuid;
		$this->uuid = $loginData->uuid;
		$this->rewriteData = new RewriteData();
		$this->fallbackTracker = new FallbackTracker();
	}

	public function getLoginPacket() : LoginPacket
	{
		return clone $this->loginPacket;
	}

	public function sendDataPacket(ClientboundPacket $packet) : void
	{
		$this->upstreamSession->sendDataPacket($packet);
	}

	public function sendToBackend(DataPacket $packet) : void
	{
		if ($this->downstreamConnection === null) {
			$this->upstreamSession->getLogger()->debug('Cannot send packet to backend: downstream connection is null');

			return;
		}
		$this->downstreamConnection->sendGamePacket($packet);
	}

	/**
	 * Forwards an encoded packet buffer to the active backend.
	 */
	public function forwardToBackend(string $buffer) : void
	{
		if ($this->downstreamConnection instanceof BackendConnection) {
			$this->downstreamConnection->sendRaw($buffer);
		}
	}

	/**
	 * Flushes queued packets to the active backend (reusing an unchanged client batch when possible) and any pending backend.
	 *
	 * @param string[]|null $batch
	 */
	public function flushBackend(?array $batch = null, string $payload = '') : void
	{
		if ($this->downstreamConnection instanceof BackendConnection) {
			$this->downstreamConnection->flush($batch, $payload);
		}
		$this->pendingConnection?->flush();
	}

	public function getNetworkSession() : NetworkSession
	{
		return $this->upstreamSession;
	}

	public function getLoginData() : LoginData
	{
		return $this->loginData;
	}

	public function getName() : string
	{
		return $this->loginData->username;
	}

	public function setDownstream(BackendClient $client) : void
	{
		$this->downstreamConnection = $client;
	}

	public function getDownstream() : ?BackendClient
	{
		return $this->downstreamConnection;
	}

	public function getPendingDownstream() : ?BackendConnection
	{
		return $this->pendingConnection;
	}

	public function getUuid() : UuidInterface
	{
		return $this->uuid;
	}

	public function getXuid() : string
	{
		return $this->xuid;
	}

	public function hasJoined() : bool
	{
		return $this->hasJoined;
	}

	public function markJoined() : void
	{
		$this->hasJoined = true;
	}

	public function sendCacheStatus() : void
	{
		if ($this->downstreamConnection === null) {
			return;
		}

		if ($this->cacheStatusPacket !== null) {
			$this->sendToBackend($this->cacheStatusPacket);
		}
	}

	public function setCacheStatusPacket(ClientCacheStatusPacket $packet) : void
	{
		$this->cacheStatusPacket = $packet;
	}

	public function getCacheStatusPacket() : ?ClientCacheStatusPacket
	{
		return $this->cacheStatusPacket;
	}

	public function setRequestedChunkRadius(int $radius, int $maxRadius = 0) : void
	{
		if ($radius > 0) {
			$this->requestedChunkRadius = $radius;
			$this->requestedMaxChunkRadius = $maxRadius > 0 ? $maxRadius : $radius;
		}
	}

	public function getRequestedChunkRadius() : int
	{
		return $this->requestedChunkRadius;
	}

	public function getRequestedMaxChunkRadius() : int
	{
		return $this->requestedMaxChunkRadius;
	}

	public function createChunkRadiusPacket() : RequestChunkRadiusPacket
	{
		return RequestChunkRadiusPacket::create($this->requestedChunkRadius, $this->requestedMaxChunkRadius);
	}

	public function setHandler(AbstractDownstreamPacketHandler $handler) : void
	{
		$this->handler = $handler;
		if ($this->downstreamConnection instanceof BackendConnection) {
			$this->downstreamConnection->setHandler($handler);
		}
	}

	public function handleBackendPacket(DataPacket $packet) : void
	{
		if ($this->handler !== null && $packet->handle($this->handler)) {
			return;
		}
		if ($packet instanceof ClientboundPacket) {
			$this->sendDataPacket($packet);
		}
	}

	public function sendMessage(string $message) : void
	{
		$this->upstreamSession->onMessage($message);
	}

	public function sendPopup(string $message) : void
	{
		$this->upstreamSession->onPopup($message);
	}

	public function sendTip(string $message) : void
	{
		$this->upstreamSession->onTip($message);
	}

	public function sendJukeboxPopup(string $message) : void
	{
		$this->upstreamSession->onJukeboxPopup($message);
	}

	public function sendTitle(string $title, string $subtitle = '', int $fadeIn = 0, int $stay = 0, int $fadeOut = 0) : void
	{
		if ($fadeIn >= 0 && $stay >= 0 && $fadeOut >= 0) {
			$this->upstreamSession->onTitleDuration($fadeIn, $stay, $fadeOut);
		}

		if ($subtitle !== '') {
			$this->upstreamSession->onSubTitle($subtitle);
		}

		$this->upstreamSession->onTitle($title);
	}

	public function sendToastNotification(string $title, string $body) : void
	{
		$this->upstreamSession->onToastNotification($title, $body);
	}

	public function sendActionBar(string $actionBar) : void
	{
		$this->upstreamSession->onActionBar($actionBar);
	}

	/**
	 * Sends a Form to the player, or queue to send it if a form is already open.
	 *
	 * @throws \JsonException
	 */
	public function sendForm(Form $form) : void
	{
		$id = $this->formIdCounter++;
		$this->getNetworkSession()->onFormSent($id, $form);
		$this->forms[$id] = $form;
	}

	public function onFormSubmit(int $formId, mixed $responseData) : bool
	{
		if (!isset($this->forms[$formId])) {
			$this->getServer()->getLogger()->debug("Got unexpected response for form $formId");

			return false;
		}

		try {
			$this->forms[$formId]->handleResponse($this, $responseData);
		} catch (FormValidationException $e) {
			$this->getServer()->getLogger()->critical('Failed to validate form ' . get_class($this->forms[$formId]) . ': ' . $e->getMessage());
			$this->getServer()->getLogger()->logException($e);
		} catch (\Throwable $e) {
			$this->getServer()->getLogger()->error('Unhandled exception in form ' . get_class($this->forms[$formId]) . ': ' . $e->getMessage());
			$this->getServer()->getLogger()->logException($e);
		} finally {
			unset($this->forms[$formId]);
		}

		return true;
	}

	/**
	 * @internal
	 * Returns whether the server is waiting for a response for a form with the given ID.
	 */
	public function hasPendingForm(int $formId) : bool
	{
		return isset($this->forms[$formId]);
	}

	/**
	 * Closes the current viewing form and forms in queue.
	 */
	public function closeAllForms() : void
	{
		$this->getNetworkSession()->onCloseAllForms();
	}

	public function disconnect(?string $reason = null, ?string $logReason = null) : void
	{
		$this->upstreamSession->disconnect($reason ?? TranslationFactory::translate('player.disconnect.default'), $logReason);
	}

	/**
	 * Returns false while a dimension change from an earlier transfer is still in progress.
	 */
	public function canSwitchServer() : bool
	{
		return $this->rewriteData->transferCallback === null;
	}

	/**
	 * Promotes a pending backend connection to active and closes the previous backend connection.
	 */
	public function activateConnection(BackendConnection $connection) : void
	{
		$old = $this->downstreamConnection;
		$this->downstreamConnection = $connection;
		if ($this->pendingConnection === $connection) {
			++$this->pendingAttemptToken;
			$this->pendingConnection = null;
			$this->pendingTargetServer = null;
			$this->pendingAttemptsMade = 0;
			$this->pendingIsTransfer = false;
		}
		$this->previousBackendServer = $this->backendServer;
		$this->backendServer = $connection->getServer();
		$this->fallbackTracker->clear($connection->getServer()->getName());

		if ($old !== null && $old !== $connection) {
			$old->close();
		}
	}

	/**
	 * Fires the transferred event and resumes any pending backend connection waiting for the dimension change.
	 */
	public function onTransferCompleted() : void
	{
		if ($this->backendServer !== null) {
			$from = $this->previousBackendServer;
			$this->previousBackendServer = null;
			$event = new PlayerTransferredEvent($this, $from, $this->backendServer);
			$event->call();
		}

		if ($this->pendingConnection !== null && !$this->pendingConnection->isClosed()) {
			$this->pendingConnection->resume();
		}
	}

	/**
	 * Closes both active and pending backend connections.
	 */
	public function leaveBackends() : void
	{
		++$this->pendingAttemptToken;
		$pending = $this->pendingConnection;
		$active = $this->downstreamConnection;
		$this->pendingConnection = null;
		$this->pendingTargetServer = null;
		$this->pendingAttemptsMade = 0;
		$this->pendingIsTransfer = false;
		$this->downstreamConnection = null;
		$this->rewriteData->transferCallback = null;

		$pending?->close();
		$active?->close();
	}

	public function transferToBackend(BackendServer $server) : void
	{
		if (!$this->upstreamSession->isConnected()) {
			return;
		}

		$event = new PlayerServerTransferEvent(
			$this,
			$this->downstreamConnection !== null ? $this->backendServer : null,
			$server,
			TranslationFactory::translate('player.disconnect.default')
		);
		$event->call();
		if ($event->isCancelled()) {
			if ($this->downstreamConnection === null) {
				$this->disconnect($event->getCancelReason(), 'Initial transfer cancelled by plugin');
			}

			return;
		}

		$target = $event->getTargetServer();

		if ($this->backendServer?->getName() === $target->getName() && $this->downstreamConnection !== null && $this->pendingTargetServer === null) {
			return;
		}

		if ($this->pendingTargetServer?->getName() === $target->getName()) {
			return;
		}

		$this->fallbackTracker->clear($target->getName());
		$this->startBackendConnection($target, $this->downstreamConnection !== null);
	}

	/**
	 * Moves the player to another backend inside the proxy without sending a TransferPacket to the client.
	 */
	public function transfer(BackendServer $server) : void
	{
		$this->transferToBackend($server);
	}

	/**
	 * Selects an available fallback backend and connects to it inside the proxy, or disconnects cleanly if none remain.
	 */
	public function tryFallbackOrDisconnect(?BackendServer $failed = null, ?string $reason = null) : void
	{
		if (!$this->upstreamSession->isConnected()) {
			return;
		}

		$failedServer = $failed ?? $this->backendServer;
		$excluded = $this->fallbackTracker->getExcluded(microtime(true));

		$fallback = null;
		try {
			$fallback = $this->proxyServer->getServerManager()->selectFallback($failedServer, $excluded);
		} catch (ServerException) {
		}

		$disconnectMessage = $failedServer !== null
			? TranslationFactory::translate('proxy.backend.disconnected', [$failedServer->getName()])
			: TranslationFactory::translate('proxy.backend.unavailable');

		if ($failedServer !== null) {
			$event = new PlayerBackendDisconnectEvent(
				$this,
				$failedServer,
				$reason ?? 'Connection lost',
				false,
				$fallback,
				$disconnectMessage
			);
			$event->call();
			$fallback = $event->getFallbackServer();
			$disconnectMessage = $event->getDisconnectMessage();
		}

		if ($fallback === null) {
			$failedName = $failedServer?->getName() ?? 'backend';
			$this->upstreamSession->getLogger()->warning("Backend '$failedName' unavailable and no fallback server left, disconnecting");
			$this->disconnect($disconnectMessage, $reason ?? 'No fallback server available');

			return;
		}

		if ($this->rewriteData->entityId !== 0 && $failedServer !== null) {
			$this->sendMessage(TranslationFactory::translate('player.fallback.connecting', [$failedServer->getName(), $fallback->getName()]));
		}

		$this->startBackendConnection($fallback, false);
	}

	public function onBackendDisconnectPacket(BackendConnection $connection, DisconnectPacket $packet) : void
	{
		if ($connection !== $this->downstreamConnection && $connection !== $this->pendingConnection) {
			return;
		}

		$server = $connection->getServer();
		$isShutdown = DisconnectClassifier::isShutdown($packet->reason, $packet->message);
		$connection->close();

		if ($isShutdown) {
			$this->onBackendLost($connection, $packet->message ?? 'Server closed', true);

			return;
		}

		$kickReason = ($packet->message !== null && trim($packet->message) !== '')
			? $packet->message
			: TranslationFactory::translate('player.disconnect.default');

		if ($connection === $this->pendingConnection && $this->downstreamConnection !== null && !$this->isClosedConnection($this->downstreamConnection)) {
			++$this->pendingAttemptToken;
			$this->pendingConnection = null;
			$this->pendingTargetServer = null;
			$this->pendingAttemptsMade = 0;
			$this->pendingIsTransfer = false;
			$this->upstreamSession->getLogger()->info("Backend '{$server->getName()}' rejected transfer: $kickReason");
			$this->sendMessage(TranslationFactory::translate('player.transfer.kicked', [$server->getName(), $kickReason]));

			return;
		}

		if ($connection === $this->pendingConnection) {
			++$this->pendingAttemptToken;
			$this->pendingConnection = null;
			$this->pendingTargetServer = null;
			$this->pendingAttemptsMade = 0;
			$this->pendingIsTransfer = false;
		}
		if ($connection === $this->downstreamConnection) {
			$this->downstreamConnection = null;
			$this->rewriteData->transferCallback = null;
		}

		$event = new PlayerBackendDisconnectEvent($this, $server, $kickReason, true, null, $kickReason);
		$event->call();

		$fallback = $event->getFallbackServer();
		if ($fallback !== null) {
			$this->startBackendConnection($fallback, false);

			return;
		}

		$disconnectMessage = $event->getDisconnectMessage();
		$this->upstreamSession->getLogger()->info("Kicked by backend '{$server->getName()}': $disconnectMessage");
		$this->disconnect($disconnectMessage, "Kicked by {$server->getName()}: $disconnectMessage");
	}

	public function onBackendLoginRejected(BackendConnection $connection, int $playStatus) : void
	{
		if ($connection !== $this->downstreamConnection && $connection !== $this->pendingConnection) {
			return;
		}

		$connection->close();
		$this->onBackendLost($connection, "Login rejected (status $playStatus)", true);
	}

	public function onBackendLost(BackendConnection $connection, string $reason, bool $skipRetry = false) : void
	{
		$connection->close();
		if (!$this->upstreamSession->isConnected()) {
			return;
		}

		$server = $connection->getServer();

		if ($connection === $this->pendingConnection) {
			$this->pendingConnection = null;
			$wasTransfer = $this->pendingIsTransfer;
			$attemptsMade = $this->pendingAttemptsMade;
			$token = $this->pendingAttemptToken;
			$policy = $this->getRetryPolicy();

			if ($policy->shouldRetry($attemptsMade, $skipRetry)) {
				$nextAttempt = $attemptsMade + 1;
				$this->upstreamSession->getLogger()->warning("Pending backend '{$server->getName()}' failed ($reason), retrying attempt {$nextAttempt}/{$policy->getMaxAttempts()}...");
				$this->proxyServer->getScheduler()->scheduleDelayed(function () use ($token, $server, $nextAttempt) : void {
					if (!$this->upstreamSession->isConnected() || $this->pendingAttemptToken !== $token) {
						return;
					}
					$this->startBackendConnection($server, $this->pendingIsTransfer, $nextAttempt);
				}, $policy->getRetryDelayTicks());

				return;
			}

			++$this->pendingAttemptToken;
			$this->pendingTargetServer = null;
			$this->pendingAttemptsMade = 0;
			$this->pendingIsTransfer = false;
			$this->fallbackTracker->markFailed($server->getName(), microtime(true));

			$this->upstreamSession->getLogger()->warning("Pending backend '{$server->getName()}' failed: $reason");

			if ($wasTransfer && $this->downstreamConnection !== null && !$this->isClosedConnection($this->downstreamConnection)) {
				$this->sendMessage(TranslationFactory::translate('player.transfer.failed', [$server->getName(), $reason]));

				return;
			}

			$this->tryFallbackOrDisconnect($server, $reason);

			return;
		}

		if ($connection === $this->downstreamConnection) {
			$this->downstreamConnection = null;
			$this->rewriteData->transferCallback = null;
			$this->fallbackTracker->markFailed($server->getName(), microtime(true));

			$this->upstreamSession->getLogger()->warning("Active backend '{$server->getName()}' lost: $reason");

			if ($this->pendingTargetServer !== null) {
				$this->pendingIsTransfer = false;

				return;
			}

			$this->tryFallbackOrDisconnect($server, $reason);
		}
	}

	private function startBackendConnection(BackendServer $server, bool $isTransfer, int $attempt = 1) : void
	{
		$token = ++$this->pendingAttemptToken;
		$oldPending = $this->pendingConnection;
		$this->pendingConnection = null;
		$oldPending?->close();

		$transportType = $server->getTransport() ?? TransportType::fromProtocol($this->getProtocol());
		$transport = $this->proxyServer->getBackendTransport($transportType);
		$policy = $this->getRetryPolicy();

		$this->upstreamSession->getLogger()->info("Connecting to server: {$server->getName()} ({$server->getAddress()}:{$server->getPort()} over {$transportType->value})");

		$connection = new BackendConnection($this, $server, $transport);
		$this->pendingConnection = $connection;
		$this->pendingTargetServer = $server;
		$this->pendingAttemptsMade = $attempt;
		$this->pendingIsTransfer = $isTransfer;
		$connection->connect();

		$this->proxyServer->getScheduler()->scheduleDelayed(function () use ($token, $connection) : void {
			if (
				!$this->upstreamSession->isConnected()
				|| $this->pendingAttemptToken !== $token
				|| $this->pendingConnection !== $connection
				|| $connection->isClosed()
				|| !$this->canSwitchServer()
			) {
				return;
			}

			$connection->close();
			$this->onBackendLost($connection, 'Connection timed out');
		}, $policy->getTimeoutTicks());
	}

	private function getRetryPolicy() : RetryPolicy
	{
		$network = $this->proxyServer->getConfig()->getNetworkSettings();

		return new RetryPolicy(
			$network->getBackendConnectAttempts(),
			$network->getBackendConnectTimeout()
		);
	}

	private function isClosedConnection(BackendClient $client) : bool
	{
		return $client instanceof BackendConnection && $client->isClosed();
	}

	public function getBackendRuntimeId() : ?int
	{
		return $this->backendRuntimeId;
	}

	public function setBackendRuntimeId(?int $id) : void
	{
		$this->backendRuntimeId = $id;
	}

	public function hasPermission(string $permission) : bool
	{
		return $this->getServer()->getPermissionManager()->hasPermission($this->getName(), $permission, $this->getXuid());
	}

	public function getServer() : ProxyServer
	{
		return $this->proxyServer;
	}

	/**
	 * Returns the protocol id of player.
	 */
	public function getProtocol() : int
	{
		return $this->upstreamSession->getProtocolId();
	}

	/**
	 * Returns the Minecraft version of player.
	 */
	public function getMinecraftVersion() : string
	{
		return Utils::protocolIdToVersion($this->getProtocol()) ?? "unknown";
	}

	/**
	 * Returns the backend server information.
	 */
	public function getBackendServer() : ?BackendServer
	{
		return $this->backendServer;
	}

	/**
	 * Returns the latency of player.
	 */
	public function getPing() : int
	{
		return $this->getNetworkSession()->getPing();
	}

	public function getRewriteData() : RewriteData
	{
		return $this->rewriteData;
	}

	public function addEntity(int $id) : void
	{
		$this->entities[$id] = $id;
	}

	public function removeEntity(int $id) : void
	{
		unset($this->entities[$id]);
	}

	public function clearEntities() : void
	{
		$this->entities = [];
	}

	public function getEntities() : array
	{
		return $this->entities;
	}

	public function addBossbar(int $id) : void
	{
		$this->bossbars[$id] = $id;
	}

	public function removeBossbar(int $id) : void
	{
		unset($this->bossbars[$id]);
	}

	public function clearBossbars() : void
	{
		$this->bossbars = [];
	}

	public function getBossbars() : array
	{
		return $this->bossbars;
	}

	public function addPlayerToList(string $uuid) : void
	{
		$this->playerList[$uuid] = $uuid;
	}

	public function removePlayerFromList(string $uuid) : void
	{
		unset($this->playerList[$uuid]);
	}

	public function clearPlayerList() : void
	{
		$this->playerList = [];
	}

	public function getPlayerList() : array
	{
		return $this->playerList;
	}

	public function addObjective(string $id) : void
	{
		$this->scoreboards[$id] = $id;
	}

	public function removeObjective(string $id) : void
	{
		unset($this->scoreboards[$id]);
	}

	public function clearScoreboards() : void
	{
		$this->scoreboards = [];
	}

	public function getScoreboards() : array
	{
		return $this->scoreboards;
	}
}
