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

namespace aquarelay;

use aquarelay\command\sender\ConsoleCommandSender;
use aquarelay\command\SimpleCommandMap;
use aquarelay\config\ProxyConfig;
use aquarelay\event\default\server\ServerStartEvent;
use aquarelay\event\default\server\ServerStopEvent;
use aquarelay\lang\Language;
use aquarelay\lang\TranslationFactory;
use aquarelay\network\auth\AuthKeyStore;
use aquarelay\network\backend\BackendTransport;
use aquarelay\network\backend\nethernet\NetherNetBackendThread;
use aquarelay\network\backend\raknet\RakNetBackendThread;
use aquarelay\network\compression\ZlibCompressor;
use aquarelay\network\encryption\EncryptionUtils;
use aquarelay\network\nethernet\NetherNetInterface;
use aquarelay\network\nethernet\NetherNetPacketSender;
use aquarelay\network\nethernet\NetherNetServerFactory;
use aquarelay\network\NetworkSession;
use aquarelay\network\NetworkSessionManager;
use aquarelay\network\raklib\RakLibInterface;
use aquarelay\network\raklib\RakLibPacketSender;
use aquarelay\network\TransportType;
use aquarelay\permission\PermissionManager;
use aquarelay\player\Player;
use aquarelay\player\PlayerManager;
use aquarelay\plugin\loader\PharPluginLoader;
use aquarelay\plugin\PluginLoader;
use aquarelay\plugin\PluginManager;
use aquarelay\resourcepack\ResourcePackManager;
use aquarelay\server\ServerManager;
use aquarelay\task\TaskScheduler;
use aquarelay\utils\Colors;
use aquarelay\utils\ConsoleReaderThread;
use aquarelay\utils\MainLogger;
use aquarelay\utils\SignalHandler;
use aquarelay\utils\Utils;
use pmmp\thread\Thread;
use pmmp\thread\ThreadSafeArray;
use pocketmine\network\mcpe\protocol\PacketPool;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\StartGamePacket;
use pocketmine\network\mcpe\protocol\types\ServerTelemetryData;
use pocketmine\snooze\SleeperHandler;
use pocketmine\snooze\SleeperHandlerEntry;
use function count;
use function error_get_last;
use function extension_loaded;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function fwrite;
use function intdiv;
use function is_dir;
use function max;
use function microtime;
use function min;
use function mkdir;
use function random_int;
use function register_shutdown_function;
use function round;
use function set_exception_handler;
use function strtolower;
use const DIRECTORY_SEPARATOR;
use const E_COMPILE_ERROR;
use const E_CORE_ERROR;
use const E_ERROR;
use const E_PARSE;
use const E_USER_ERROR;
use const PHP_INT_MAX;
use const STDERR;

class ProxyServer
{
	public const NAME = 'AquaRelay';
	public const VERSION = '1.1.1'; // Semver
	public const IS_DEVELOPMENT = false;
	private const TICK_INTERVAL = 0.05;
	private const MAX_TICK_DELAY = 1.0; // ticks we are even further behind with are skipped
	private const MAX_NETWORK_THREADS = 4;
	private const MIN_CONNECTIONS_PER_THREAD = 50;
	public RakLibInterface $interface;
	private ?NetherNetInterface $netherNetInterface = null;
	/** @var list<BackendTransport> */
	private array $rakNetBackendTransports = [];
	private BackendTransport $netherNetBackendTransport;
	private MainLogger $logger;
	private ProxyConfig $config;
	private Language $language;
	private static ?self $instance = null;
	private PlayerManager $playerManager;
	private PluginManager $pluginManager;
	private TaskScheduler $taskScheduler;
	private ServerManager $serverManager;
	private SimpleCommandMap $commandMap;
	private PermissionManager $permissionManager;
	private ResourcePackManager $resourcePackManager;
	private bool $crashed = false;
	private bool $interrupted = false;

	private ConsoleCommandSender $consoleSender;

	private ThreadSafeArray $consoleQueue;

	private float $startProcessTime;

	private SleeperHandler $sleeper;

	private AuthKeyStore $authKeyStore;

	public function __construct(
		private string $dataPath,
		private string $resourcePath
	) {
		if (self::$instance !== null) {
			throw new \LogicException('Server instance is already initialized');
		}

		$this->consoleSender = new ConsoleCommandSender($this);

		$this->consoleQueue = new ThreadSafeArray();

		$this->sleeper = new SleeperHandler();

		$consoleThread = new ConsoleReaderThread($this->consoleQueue, $this->sleeper->addNotifier($this->handleConsoleInput(...)));
		$consoleThread->start(Thread::INHERIT_NONE);

		self::$instance = $this;
		$this->startProcessTime = microtime(true);
		$configFile = $this->dataPath . 'config.yml';

		if (!file_exists($configFile)) {
			$source = $this->resourcePath . 'config.yml';

			if (!file_exists($source)) {
				throw new \RuntimeException('Default configuration file missing in resources folder');
			}

			$data = file_get_contents($source);
			if ($data === false) {
				throw new \RuntimeException('Failed to read default config.yml from resources');
			}

			if (file_put_contents($configFile, $data) === false) {
				throw new \RuntimeException('Failed to create config.yml. Please check permissions.');
			}
		}
		$this->config = ProxyConfig::load($configFile, $this->resourcePath);
		$this->logger = new MainLogger('Main Thread', $this->getConfig()->getMiscSettings()->getLogName(), $this->isDebug());

		$selectedLang = $this->getConfig()->getMiscSettings()->getSelectedLanguage();
		$this->language = new Language($selectedLang);
		$this->logger->info(TranslationFactory::languageSelected($this->language->getFullName(), $this->language->getLang()));

		if (self::IS_DEVELOPMENT) {
			$this->logger->warning('You are using development build. Be careful, your progress may be lost in future.');
		}

		$this->logger->info('Loading server configuration');

		$this->logger->info('Starting ' . $this->getName() . ' version ' . $this->getVersion());
		$this->logger->info('This server is running Minecraft: Bedrock Edition ' . Colors::AQUA . 'v' . $this->getMinecraftVersion());

		$this->permissionManager = new PermissionManager($this->getConfig());
		$this->commandMap = new SimpleCommandMap();
		$this->playerManager = new PlayerManager();
		$this->taskScheduler = new TaskScheduler();
		$this->resourcePackManager = new ResourcePackManager(
			$this,
			$this->getConfig()->getResourcePackSettings(),
			$this->dataPath
		);

		set_exception_handler(fn(\Throwable $e) => $this->crash($e));
		register_shutdown_function(function () : void {
			$error = error_get_last();
			if ($error !== null && ($error['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR)) !== 0) {
				$this->crash(new \Error("{$error['message']} in {$error['file']}:{$error['line']}"));
			}
		});

		register_shutdown_function([$this, 'shutdown']);

		// signals can arrive while we hold the lock of the sleeper, and the threads need it to stop
		new SignalHandler(function () : void {
			$this->interrupted = true;
		});

		$threshold = $this->getConfig()->getNetworkSettings()->getBatchThreshold();
		$compressionThreshold = $threshold >= 0 ? $threshold : null;

		$compressionLevel = $this->getConfig()->getNetworkSettings()->getCompressionLevel();
		if ($compressionLevel < 1 || $compressionLevel > 9) {
			throw new \RuntimeException('Compression level must be between 1 and 9');
		}

		ZlibCompressor::setInstance(new ZlibCompressor($compressionLevel, $compressionThreshold, ZlibCompressor::DEFAULT_MAX_DECOMPRESSION_SIZE));
		$this->logger->debug('ZLib compressor initialized');

		// the packet decodes into this property by reference, PHP refuses that as long as it has no value
		$startGame = new StartGamePacket();
		$startGame->serverTelemetryData = new ServerTelemetryData('', '', '', '');
		PacketPool::getInstance()->registerPacket($startGame);

		$this->logger->info('Initializing RakLib Interface...');
		$networkThreads = max(1, min(self::MAX_NETWORK_THREADS, intdiv(Utils::getCpuCount(), 2)));
		$this->interface = new RakLibInterface($this->dataPath, $this->logger, $this->getAddress(), $this->getPort(), $this->getConfig()->getNetworkSettings()->getMaxMtu(), $this->sleeper, $networkThreads);
		$this->interface->setName($this);

		$this->authKeyStore = new AuthKeyStore($this->logger, $this->sleeper);
		$this->authKeyStore->fetch();

		$this->interface->setHandlers(
			$this->handleConnect(...),
			$this->handlePacket(...),
			$this->handleDisconnect(...),
			$this->handlePing(...)
		);

		$this->logger->info('Initializing NetherNet Interface...');
		$connectTimeout = $this->getConfig()->getNetworkSettings()->getBackendConnectTimeout();
		for ($i = 0; $i < $networkThreads; ++$i) {
			$this->rakNetBackendTransports[] = new BackendTransport(
				$this->sleeper,
				fn(SleeperHandlerEntry $entry) => new RakNetBackendThread($this->logger, $entry, (float) $connectTimeout),
				$this->logger
			);
		}
		$this->netherNetBackendTransport = new BackendTransport(
			$this->sleeper,
			fn(SleeperHandlerEntry $entry) => new NetherNetBackendThread(
				$this->logger,
				$entry,
				EncryptionUtils::getPrivateKeyPem(),
				$this->getConfig()->getNetworkSettings()->getNetherNetSettings()->isVerboseLogging(),
				$connectTimeout
			),
			$this->logger,
			encryptsGamePackets: false
		);
		$this->netherNetInterface = $this->createNetherNetInterface();
		$this->netherNetInterface?->setName($this);
		$this->netherNetInterface?->setHandlers(
			$this->handleNetherNetConnect(...),
			$this->handlePacket(...),
			$this->handleDisconnect(...),
			$this->handlePing(...)
		);

		$this->serverManager = new ServerManager($this->getConfig()->getServerSettings());

		$pluginsPath = $this->dataPath . 'plugins' . DIRECTORY_SEPARATOR;
		if (!is_dir($pluginsPath)) {
			@mkdir($pluginsPath, 0o755, true);
		}

		$pluginLoader = new PluginLoader($this, $pluginsPath);
		$this->pluginManager = new PluginManager($this, $pluginLoader);
		$this->pluginManager->registerLoader(new PharPluginLoader($this, $pluginsPath));
		$this->pluginManager->loadPlugins();

		$this->logger->info("Listening on {$this->getAddress()}:{$this->getPort()}");

		$this->interface->start();
		$this->netherNetInterface?->start();

		$this->logger->info('Proxy started! (' . round(microtime(true) - $this->startProcessTime, 3) . 's)');

		$event = new ServerStartEvent($this->startProcessTime);
		$event->call();

		$this->start();
	}

	/**
	 * Returns a server instance, can be nullable.
	 */
	public static function getInstance() : ?ProxyServer
	{
		return self::$instance;
	}

	/**
	 * Returns the configuration of proxy.
	 */
	public function getConfig() : ProxyConfig
	{
		return $this->config;
	}

	public function getLanguage() : Language
	{
		return $this->language;
	}

	public function getLogger() : MainLogger
	{
		return $this->logger;
	}

	public function getAddress() : string
	{
		return $this->getConfig()->getNetworkSettings()->getBindAddress();
	}

	public function getPort() : int
	{
		return $this->getConfig()->getNetworkSettings()->getBindPort();
	}

	public function getMotd() : string
	{
		return $this->getConfig()->getGameSettings()->getMotd();
	}

	public function getSubMotd() : string
	{
		return $this->getConfig()->getGameSettings()->getSubMotd();
	}

	public function isDebug() : bool
	{
		return $this->getConfig()->getMiscSettings()->isDebugMode();
	}

	public function getMaxPlayers() : int
	{
		return $this->getConfig()->getGameSettings()->getMaxPlayers();
	}

	/**
	 * Returns all online proxied players.
	 */
	public function getOnlinePlayers() : array
	{
		return $this->playerManager->all();
	}

	/**
	 * Returns count of online proxied players.
	 */
	public function getOnlinePlayerCount() : int
	{
		return count($this->getOnlinePlayers());
	}

	/**
	 * Returns the latest supported version of Minecraft.
	 */
	public function getMinecraftVersion() : string
	{
		return ProtocolInfo::MINECRAFT_VERSION_NETWORK;
	}

	public function getName() : string
	{
		return self::NAME;
	}

	public function getVersion() : string
	{
		return self::VERSION;
	}

	public function getDataPath() : string
	{
		return $this->dataPath;
	}

	public function getResourcePath() : string
	{
		return $this->resourcePath;
	}

	public function getPlayerManager() : PlayerManager
	{
		return $this->playerManager;
	}

	public function getPluginManager() : PluginManager
	{
		return $this->pluginManager;
	}

	public function getScheduler() : TaskScheduler
	{
		return $this->taskScheduler;
	}

	public function getServerManager() : ServerManager {
		return $this->serverManager;
	}

	/**
	 * Returns the command map.
	 */
	public function getCommandMap() : SimpleCommandMap
	{
		return $this->commandMap;
	}

	/**
	 * Returns the permission manager.
	 */
	public function getPermissionManager() : PermissionManager
	{
		return $this->permissionManager;
	}

	/**
	 * Returns the resource pack manager.
	 */
	public function getResourcePackManager() : ResourcePackManager
	{
		return $this->resourcePackManager;
	}

	/**
	 * Returns the tick sleeper handler.
	 */
	public function getTickSleeper() : SleeperHandler
	{
		return $this->sleeper;
	}

	/**
	 * Returns the keys the logins of players are checked with.
	 */
	public function getAuthKeyStore() : AuthKeyStore
	{
		return $this->authKeyStore;
	}

	public function getRakLibInterface(): RakLibInterface
	{
		return $this->interface;
	}

	/**
	 * Returns null if NetherNet is disabled or not available.
	 */
	public function getNetherNetInterface() : ?NetherNetInterface
	{
		return $this->netherNetInterface;
	}

	/**
	 * Returns the threaded backend transport a new connection of the given transport type should use.
	 */
	public function getBackendTransport(TransportType $transport) : BackendTransport
	{
		if ($transport === TransportType::NETHERNET) {
			return $this->netherNetBackendTransport;
		}

		$best = $this->rakNetBackendTransports[0];
		foreach ($this->rakNetBackendTransports as $candidate) {
			// small proxies don't need more than one thread
			if ($candidate->getConnectionCount() < self::MIN_CONNECTIONS_PER_THREAD) {
				return $candidate;
			}
			if ($candidate->getConnectionCount() < $best->getConnectionCount()) {
				$best = $candidate;
			}
		}

		return $best;
	}

	public function handleConsoleInput() : void
	{
		while (($line = $this->consoleQueue->shift()) !== null) {
			$this->getCommandMap()->dispatch($this->consoleSender, $line);
		}
	}

	public function getPlayerByName(string $name) : ?Player
	{
		foreach($this->getOnlinePlayers() as $player) {
			if (strtolower($player->getName()) === strtolower($name)) {
				return $player;
			}
		}

		return null;
	}

	public function broadcastMessage(string $message) : void
	{
		foreach ($this->getOnlinePlayers() as $player) {
			/** @var Player $player */
			$player->sendMessage($message);
		}
	}

	public function shutdown() : void
	{
		$shutdownStart = microtime(true);

		foreach ($this->getOnlinePlayers() as $player) {
			/** @var Player $player */
			$player->disconnect(TranslationFactory::translate('proxy.shutdown'));
		}

		$event = new ServerStopEvent($shutdownStart);
		$event->call();

		foreach ($this->pluginManager->getPlugins() as $plugin) {
			if ($plugin->isEnabled()) {
				try {
					$this->pluginManager->disablePlugin($plugin);
				} catch (\Throwable $e) {
					$this->logger->error('Failed to disable plugin ' . $plugin->getName() . ': ' . $e->getMessage());
					$this->logger->logException($e);
				}
			}
		}

		$this->taskScheduler->cancelAllTasks();
		$this->taskScheduler->shutdown();

		foreach ($this->rakNetBackendTransports as $transport) {
			$transport->shutdown();
		}
		$this->netherNetBackendTransport->shutdown();
		$this->netherNetInterface?->shutdown();
		$this->interface->shutdown();

		$duration = round(microtime(true) - $shutdownStart, 3);
		$this->logger->info("Shutdown completed in {$duration}s.");
		$this->logger->shutdown();
		@Utils::kill(Utils::pid());
	}

	/**
	 * Packets and console input are handled as soon as they arrive, the threads wake us up for them. Only timed things
	 * wait for the next tick.
	 */
	public function start() : void
	{
		$nextTick = microtime(true);

		try {
			for (;;) {
				if ($this->interrupted) {
					$this->shutdown();
				}
				$this->tick();

				$nextTick = max($nextTick + self::TICK_INTERVAL, microtime(true) - self::MAX_TICK_DELAY);
				$this->sleeper->sleepUntil($nextTick);
			}
		} catch (\Throwable $e) {
			$this->crash($e);
		}
	}

	public function crash(\Throwable $e) : void
	{
		if ($this->crashed) {
			return;
		}
		$this->crashed = true;

		@fwrite(STDERR, 'The proxy has crashed: ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");

		try {
			$this->logger->emergency('The proxy has crashed due to an unhandled error!');
			$this->logger->logException($e);
			$this->logger->emergency('Forcing shutdown to avoid a frozen process.');
			$this->logger->shutdown();
		} catch (\Throwable) {
			//Already wrote to STDERR above; nothing more we can safely do.
		}

		@Utils::kill(Utils::pid());
	}

	private function tick() : void
	{
		$this->interface->tick();
		$this->netherNetInterface?->tick();
		$this->getScheduler()->processAll();
		NetworkSessionManager::getInstance()->tick($this->getConfig()->getNetworkSettings()->getLoginTimeout());
	}

	private function createNetherNetInterface() : ?NetherNetInterface
	{
		$settings = $this->getConfig()->getNetworkSettings()->getNetherNetSettings();
		if (!$settings->isEnabled()) {
			$this->logger->info('NetherNet is disabled, players on 1.26.50 and newer cannot join');

			return null;
		}
		if (!extension_loaded('datachannel')) {
			$this->logger->warning('The datachannel PHP extension is not installed, players on 1.26.50 and newer cannot join');

			return null;
		}

		$networkId = random_int(1, PHP_INT_MAX);

		$factory = NetherNetServerFactory::create(
			$settings,
			$this->logger,
			$networkId,
			$this->dataPath,
			$this->getAddress(),
			$this->getPort(),
			$this->getName(),
			$this->getMotd(),
			$this->getSubMotd(),
			$this->getMaxPlayers(),
			$this->getConfig()->getGameSettings()->getXboxAuth()
		);

		$this->logger->info("NetherNet signalling uses TCP {$this->getAddress()}:{$factory->getSignallingPort()}");

		return new NetherNetInterface($this->logger, $factory, $networkId, $this->sleeper);
	}

	private function hasTooManyConnections(string $ip) : bool
	{
		$limit = $this->getConfig()->getNetworkSettings()->getMaxConnectionsPerAddress();
		if ($limit <= 0 || NetworkSessionManager::getInstance()->countByAddress($ip) < $limit) {
			return false;
		}
		$this->logger->debug("Refused a connection, $ip already has $limit of them");

		return true;
	}

	private function handleConnect(int $sessionId, string $ip, int $port) : ?NetworkSession
	{
		if ($this->hasTooManyConnections($ip)) {
			return null;
		}

		$session = new NetworkSession(
			$this,
			NetworkSessionManager::getInstance(),
			new RakLibPacketSender($sessionId, $this->interface),
			$ip,
			$port,
			$sessionId
		);

		$session->getLogger()->info("Session opened");

		return $session;
	}

	private function handleNetherNetConnect(int $sessionId, string $ip, int $port, ?string $authenticatedPublicKey) : ?NetworkSession
	{
		if ($this->hasTooManyConnections($ip)) {
			return null;
		}

		$session = new NetworkSession(
			$this,
			NetworkSessionManager::getInstance(),
			new NetherNetPacketSender($sessionId, $this->netherNetInterface),
			$ip,
			$port,
			$sessionId,
			TransportType::NETHERNET,
			$authenticatedPublicKey
		);

		$session->getLogger()->info("Session opened over NetherNet");

		return $session;
	}

	private function handlePacket(NetworkSession $session, string $payload) : void
	{
		$session->handleEncodedPacket($payload);
	}

	private function handleDisconnect(NetworkSession $session, string $reason) : void
	{
		$session->onDisconnect($reason);
	}

	private function handlePing(NetworkSession $session, int $ping) : void
	{
		$session->setPing($ping);
	}
}
