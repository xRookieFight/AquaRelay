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

use aquarelay\command\builder\CommandParam;
use aquarelay\command\builder\CommandParamType;
use aquarelay\command\sender\CommandSender;
use aquarelay\player\Player;
use aquarelay\server\BackendServer;
use pocketmine\network\mcpe\protocol\AvailableCommandsPacket;
use pocketmine\network\mcpe\protocol\serializer\AvailableCommandsPacketAssembler;
use pocketmine\network\mcpe\protocol\serializer\AvailableCommandsPacketDisassembler;
use pocketmine\network\mcpe\protocol\types\command\CommandData;
use pocketmine\network\mcpe\protocol\types\command\CommandHardEnum;
use pocketmine\network\mcpe\protocol\types\command\CommandOverload;
use pocketmine\network\mcpe\protocol\types\command\CommandParameter;
use pocketmine\network\mcpe\protocol\types\command\CommandPermissions;
use pocketmine\network\mcpe\protocol\types\command\CommandSoftEnum;
use function array_map;
use function array_unique;
use function array_values;
use function in_array;
use function spl_object_id;
use function strtolower;
use function ucfirst;

/**
 * Builds and injects proxy command definitions and auto completion data into AvailableCommandsPacket.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class AvailableCommandsBuilder
{
	public const SOFT_ENUM_SERVERS = 'aquarelay_servers';
	public const SOFT_ENUM_PLAYERS = 'aquarelay_players';

	/**
	 * Injects proxy commands visible to the player into an AvailableCommandsPacket from the backend.
	 */
	public static function inject(AvailableCommandsPacket $packet, CommandMap $commandMap, Player $player) : AvailableCommandsPacket
	{
		$server = $player->getServer();
		$serverNames = array_map(
			static fn(BackendServer $backend) : string => $backend->getName(),
			$server->getServerManager()->getAll()
		);
		$playerNames = array_map(
			static fn(Player $online) : string => $online->getName(),
			$server->getOnlinePlayers()
		);

		return self::build($packet, $commandMap, $player, $serverNames, $playerNames);
	}

	/**
	 * Builds an AvailableCommandsPacket with proxy commands merged into the backend packet.
	 *
	 * @param list<string> $serverNames
	 * @param list<string> $playerNames
	 */
	public static function build(
		AvailableCommandsPacket $packet,
		CommandMap $commandMap,
		CommandSender $sender,
		array $serverNames = [],
		array $playerNames = []
	) : AvailableCommandsPacket {
		$disassembled = AvailableCommandsPacketDisassembler::disassemble($packet);
		$data = $disassembled->commandData;
		$softEnums = $disassembled->unusedSoftEnums;
		$hardEnums = $disassembled->unusedHardEnums;

		$existingNames = [];
		foreach ($data as $commandData) {
			$existingNames[strtolower($commandData->name)] = true;
		}

		$boolEnum = new CommandHardEnum('bool', ['true', 'false']);
		$serversEnum = new CommandSoftEnum(self::SOFT_ENUM_SERVERS, array_values($serverNames));
		$playersEnum = new CommandSoftEnum(self::SOFT_ENUM_PLAYERS, array_values($playerNames));

		$seenCommands = [];

		foreach ($commandMap->getCommands() as $command) {
			$objectId = spl_object_id($command);
			if (isset($seenCommands[$objectId])) {
				continue;
			}
			$seenCommands[$objectId] = true;

			$name = strtolower($command->getName());
			if ($name === '' || $name === 'help' || isset($existingNames[$name]) || !$command->testPermission($sender)) {
				continue;
			}

			$existingNames[$name] = true;

			$builder = $command->getBuilder();
			$aliasEnum = self::buildAliasEnum($name, $command, $commandMap);
			$overloads = self::buildOverloads($name, $builder->getOverloads(), $boolEnum, $serversEnum, $playersEnum);

			$data[] = new CommandData(
				$name,
				$builder->getDescription(),
				0,
				CommandPermissions::NORMAL,
				$aliasEnum,
				$overloads,
				[]
			);
		}

		return AvailableCommandsPacketAssembler::assemble($data, $hardEnums, $softEnums);
	}

	private static function buildAliasEnum(string $name, Command $command, CommandMap $commandMap) : ?CommandHardEnum
	{
		$aliases = [];
		foreach ($command->getAliases() as $alias) {
			$lowerAlias = strtolower($alias);
			if ($lowerAlias === '' || $lowerAlias === $name) {
				continue;
			}
			if ($commandMap->getCommand($lowerAlias) === $command) {
				$aliases[] = $lowerAlias;
			}
		}

		if ($aliases === []) {
			return null;
		}

		$aliases = array_values(array_unique($aliases));
		if (!in_array($name, $aliases, true)) {
			$aliases[] = $name;
		}

		return new CommandHardEnum(ucfirst($name) . 'Aliases', $aliases);
	}

	/**
	 * @param list<list<CommandParam>> $builderOverloads
	 *
	 * @return list<CommandOverload>
	 */
	private static function buildOverloads(
		string $commandName,
		array $builderOverloads,
		CommandHardEnum $boolEnum,
		CommandSoftEnum $serversEnum,
		CommandSoftEnum $playersEnum
	) : array {
		if ($builderOverloads === []) {
			return [
				new CommandOverload(false, [
					CommandParameter::standard(
						'args',
						AvailableCommandsPacket::ARG_TYPE_RAWTEXT,
						0,
						true
					),
				]),
			];
		}

		$result = [];
		foreach ($builderOverloads as $overloadIndex => $params) {
			$mcpeParams = [];
			foreach ($params as $param) {
				$mcpeParams[] = self::buildParameter(
					$commandName,
					$overloadIndex,
					$param,
					$boolEnum,
					$serversEnum,
					$playersEnum
				);
			}
			$result[] = new CommandOverload(false, $mcpeParams);
		}

		return $result;
	}

	private static function buildParameter(
		string $commandName,
		int $overloadIndex,
		CommandParam $param,
		CommandHardEnum $boolEnum,
		CommandSoftEnum $serversEnum,
		CommandSoftEnum $playersEnum
	) : CommandParameter {
		return match ($param->type) {
			CommandParamType::STRING => CommandParameter::standard($param->name, AvailableCommandsPacket::ARG_TYPE_STRING, 0, $param->optional),
			CommandParamType::INT => CommandParameter::standard($param->name, AvailableCommandsPacket::ARG_TYPE_INT, 0, $param->optional),
			CommandParamType::FLOAT => CommandParameter::standard($param->name, AvailableCommandsPacket::ARG_TYPE_FLOAT, 0, $param->optional),
			CommandParamType::BOOL => CommandParameter::enum($param->name, $boolEnum, CommandParameter::FLAG_FORCE_COLLAPSE_ENUM, $param->optional),
			CommandParamType::ENUM => CommandParameter::enum(
				$param->name,
				new CommandHardEnum($param->enumName ?? ($commandName . '_' . $overloadIndex . '_' . $param->name), $param->enumValues),
				0,
				$param->optional
			),
			CommandParamType::SERVER => CommandParameter::softEnum($param->name, $serversEnum, 0, $param->optional),
			CommandParamType::PLAYER => CommandParameter::softEnum($param->name, $playersEnum, 0, $param->optional),
			CommandParamType::RAW_TEXT => CommandParameter::standard($param->name, AvailableCommandsPacket::ARG_TYPE_RAWTEXT, 0, $param->optional),
		};
	}
}
