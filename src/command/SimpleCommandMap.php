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

namespace aquarelay\command;

use aquarelay\command\default\ProxyListCommand;
use aquarelay\command\default\ProxyPluginsCommand;
use aquarelay\command\default\ProxyStopCommand;
use aquarelay\command\default\ProxyTransferCommand;
use aquarelay\command\sender\CommandSender;
use aquarelay\event\default\command\CommandEvent;
use aquarelay\lang\TranslationFactory;
use aquarelay\plugin\Plugin;
use aquarelay\ProxyServer;
use function array_shift;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;
use function trim;

class SimpleCommandMap implements CommandMap {

	/** @var Command[] */
	private array $commands = [];

	/** @var array<string, Plugin> */
	private array $commandOwners = [];

	public function __construct(
		private ?\Logger $logger = null
	)
	{
		$this->registerDefaults();
	}

	public function registerDefaults() : void
	{
		$this->register(new ProxyListCommand());
		$this->register(new ProxyPluginsCommand());
		$this->register(new ProxyStopCommand());
		$this->register(new ProxyTransferCommand());
	}

	public function register(Command $command, ?Plugin $owner = null) : bool {
		$name = strtolower($command->getName());
		if ($name === '' || isset($this->commands[$name])) {
			return false;
		}

		$this->commands[$name] = $command;
		if ($owner !== null) {
			$this->commandOwners[$name] = $owner;
		}

		foreach ($command->getAliases() as $alias) {
			$lowerAlias = strtolower($alias);
			if ($lowerAlias !== '' && !isset($this->commands[$lowerAlias])) {
				$this->commands[$lowerAlias] = $command;
			}
		}

		return true;
	}

	public function unregister(string $name) : bool {
		$key = strtolower($name);
		if (!isset($this->commands[$key])) {
			return false;
		}

		$command = $this->commands[$key];
		$canonical = strtolower($command->getName());

		foreach ($this->commands as $label => $registered) {
			if ($registered === $command) {
				unset($this->commands[$label]);
			}
		}
		unset($this->commandOwners[$canonical]);

		return true;
	}

	public function unregisterPlugin(Plugin $plugin) : void {
		foreach ($this->commandOwners as $name => $owner) {
			if ($owner === $plugin) {
				$this->unregister($name);
			}
		}
	}

	public function getCommand(string $name) : ?Command
	{
		return $this->commands[strtolower($name)] ?? null;
	}

	/**
	 * Splits a command line into tokens, keeping double quoted arguments intact.
	 *
	 * @return list<string>
	 */
	public static function parseArguments(string $line) : array
	{
		$line = trim($line);
		if ($line === '') {
			return [];
		}

		$tokens = [];
		$current = '';
		$inQuotes = false;
		$hasToken = false;
		$length = strlen($line);

		for ($i = 0; $i < $length; ++$i) {
			$ch = $line[$i];

			if ($inQuotes) {
				if ($ch === '\\' && $i + 1 < $length && ($line[$i + 1] === '"' || $line[$i + 1] === '\\')) {
					$current .= $line[++$i];
				} elseif ($ch === '"') {
					$inQuotes = false;
				} else {
					$current .= $ch;
				}
			} elseif ($ch === '"') {
				$inQuotes = true;
				$hasToken = true;
			} elseif ($ch === ' ' || $ch === "\t") {
				if ($hasToken) {
					$tokens[] = $current;
					$current = '';
					$hasToken = false;
				}
			} else {
				$current .= $ch;
				$hasToken = true;
			}
		}

		if ($hasToken) {
			$tokens[] = $current;
		}

		return $tokens;
	}

	public function dispatch(CommandSender $sender, string $line) : bool
	{
		$args = self::parseArguments($line);
		$label = array_shift($args);

		if ($label === null) {
			return false;
		}

		if (str_starts_with($label, "/")) {
			$label = substr($label, 1);
		}

		$label = strtolower($label);
		if ($label === '') {
			return false;
		}

		$event = new CommandEvent($sender, $label, $args);
		$event->call();
		if ($event->isCancelled()) {
			return false;
		}

		if (!isset($this->commands[$label])) {
			$sender->sendMessage(TranslationFactory::translate('command.unknown', [$label]));
			return false;
		}

		$command = $this->commands[$label];

		if (!$command->testPermission($sender)) {
			$sender->sendMessage(TranslationFactory::translate('command.no_permission'));
			return false;
		}

		try {
			$command->execute($sender, $label, $args);
		} catch (\Throwable $e) {
			$logger = $this->logger ?? ProxyServer::getInstance()?->getLogger();
			if ($logger !== null) {
				$logger->error("Unhandled exception executing command '/{$label}': " . $e->getMessage());
				$logger->logException($e);
			}
			$sender->sendMessage(TranslationFactory::translate('command.error'));
			return false;
		}

		return true;
	}

	public function getCommands() : array {
		return $this->commands;
	}
}
