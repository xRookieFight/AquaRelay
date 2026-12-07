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

namespace aquarelay\plugin;

use aquarelay\event\HandlerList;
use aquarelay\plugin\loader\PluginLoaderInterface;
use aquarelay\ProxyServer;
use function class_exists;
use function count;
use function is_a;
use function str_starts_with;

class PluginManager
{
	/** @var Plugin[] */
	private array $plugins = [];

	public function __construct(private readonly ProxyServer $server, private readonly PluginLoader $loader) {}

	/**
	 * Loads all plugins from the plugins directory.
	 */
	public function loadPlugins() : void
	{
		$this->plugins = $this->loader->loadPlugins();

		$descriptions = [];
		foreach ($this->plugins as $name => $plugin) {
			$descriptions[$name] = $plugin->getDescription();
		}

		$resolution = PluginDependencyResolver::resolve($descriptions);

		foreach ($resolution['errors'] as $name => $error) {
			$this->server->getLogger()->error("Failed to enable plugin {$name}: {$error}");
		}

		foreach ($resolution['order'] as $name) {
			$plugin = $this->plugins[$name];
			try {
				$this->enablePlugin($plugin);
			} catch (PluginException $e) {
				$this->server->getLogger()->error("Failed to enable plugin {$plugin->getName()}: " . $e->getMessage());
				if ($e->getPrevious() !== null) {
					$this->server->getLogger()->logException($e->getPrevious());
				}
			} catch (\Throwable $e) {
				$this->server->getLogger()->error("Failed to enable plugin {$plugin->getName()}: " . $e->getMessage());
				$this->server->getLogger()->logException($e);
			}
		}
	}

	public function registerLoader(PluginLoaderInterface $loader) : void
	{
		try {
			$this->loader->registerLoader($loader);
		} catch (PluginException $e) {
			$this->server->getLogger()->error("Failed to register plugin loader: {$e->getMessage()}");
		}
	}

	/**
	 * Enables a plugin.
	 *
	 * @throws PluginException
	 */
	public function enablePlugin(Plugin $plugin) : void
	{
		if ($plugin->isEnabled()) {
			return;
		}

		if (!$this->loader->isCompatible($plugin->getDescription()->getApiVersion(), $this->server::VERSION)) {
			throw new PluginException("Plugin requires API version {$plugin->getDescription()->getApiVersion()}, server is " . ProxyServer::VERSION);
		}

		if (str_starts_with($plugin->getDescription()->getMain(), "aquarelay")) {
			throw new PluginException("You cannot use namespace aquarelay");
		}

		if (!class_exists($plugin->getDescription()->getMain(), true)){
			throw new PluginException("Main class not found");
		}

		if (!is_a($plugin->getDescription()->getMain(), Plugin::class, true)) {
			throw new PluginException("Plugin should extend " . Plugin::class);
		}

		$reflect = new \ReflectionClass($plugin->getDescription()->getMain());
		if (!$reflect->isInstantiable()){
			throw new PluginException("Plugin is not instantiable");
		}

		$dependencies = $plugin->getDescription()->getDependencies();
		foreach ($dependencies as $dep) {
			if (!isset($this->plugins[$dep])) {
				throw new PluginException("Missing required dependency '{$dep}'");
			}
			if (!$this->plugins[$dep]->isEnabled()) {
				throw new PluginException("Dependency {$dep} is not enabled");
			}
		}

		$plugin->setEnabled(true);
		try {
			$plugin->onEnable();
		} catch (\Throwable $e) {
			$plugin->setEnabled(false);
			$this->cleanupPluginResources($plugin);
			throw new PluginException($e->getMessage(), 0, $e);
		}
		$this->server->getLogger()->info('Enabled plugin: ' . $plugin->getName());
	}

	/**
	 * Disables a plugin.
	 */
	public function disablePlugin(Plugin $plugin) : void
	{
		if (!$plugin->isEnabled()) {
			return;
		}

		$plugin->setEnabled(false);
		try {
			$plugin->onDisable();
		} catch (\Throwable $e) {
			$this->server->getLogger()->error('Failed to disable plugin ' . $plugin->getName() . ': ' . $e->getMessage());
			$this->server->getLogger()->logException($e);
		} finally {
			$this->cleanupPluginResources($plugin);
		}
		$this->server->getLogger()->info('Disabled plugin: ' . $plugin->getName());
	}

	private function cleanupPluginResources(Plugin $plugin) : void
	{
		HandlerList::unregisterPlugin($plugin);
		$this->server->getCommandMap()->unregisterPlugin($plugin);
		$this->server->getScheduler()->cancelTasksByPlugin($plugin);
	}

	/**
	 * Gets a plugin by name.
	 */
	public function getPlugin(string $name) : ?Plugin
	{
		return $this->plugins[$name] ?? null;
	}

	/**
	 * Gets all loaded plugins.
	 */
	public function getPlugins() : array
	{
		return $this->plugins;
	}

	/**
	 * Gets the number of loaded plugins.
	 */
	public function getPluginCount() : int
	{
		return count($this->plugins);
	}
}
