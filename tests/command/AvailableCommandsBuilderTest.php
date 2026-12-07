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

use aquarelay\command\builder\CommandBuilder;
use aquarelay\command\builder\CommandParam;
use aquarelay\command\sender\CommandSender;
use aquarelay\ProxyServer;
use PHPUnit\Framework\TestCase;
use pocketmine\network\mcpe\protocol\AvailableCommandsPacket;
use pocketmine\network\mcpe\protocol\serializer\AvailableCommandsPacketAssembler;
use pocketmine\network\mcpe\protocol\serializer\AvailableCommandsPacketDisassembler;
use pocketmine\network\mcpe\protocol\types\command\CommandData;
use pocketmine\network\mcpe\protocol\types\command\CommandHardEnum;
use pocketmine\network\mcpe\protocol\types\command\CommandSoftEnum;
use function count;

/**
 * Tests for AvailableCommandsBuilder typed parameter encoding and alias deduplication.
 *
 * @author xRookieFight
 * @since 1.0.2
 */
final class AvailableCommandsBuilderTest extends TestCase
{
	private function makeSender(bool $allowAll = true) : CommandSender
	{
		$server = $this->createStub(ProxyServer::class);
		return new class($server, $allowAll) implements CommandSender {
			public function __construct(
				private ProxyServer $server,
				private bool $allowAll
			) {}

			public function sendMessage(string $message) : void {}
			public function getName() : string { return 'Alex'; }
			public function getServer() : ProxyServer { return $this->server; }
			public function hasPermission(string $permission) : bool { return $this->allowAll; }
		};
	}

	public function testTypedParametersOverloadsAndAutoCompletion() : void
	{
		$map = new SimpleCommandMap();
		$map->register(new class extends Command {
			public function getBuilder() : CommandBuilder
			{
				return (new CommandBuilder('manage', 'Manage proxy', '/manage', ['mg', 'm']))
					->addOverload(
						CommandParam::enum('action', ['kick', 'ban']),
						CommandParam::player('target'),
						CommandParam::rawText('reason', true)
					)
					->addOverload(
						CommandParam::server('dest'),
						CommandParam::int('count'),
						CommandParam::float('delay', true),
						CommandParam::bool('silent', true),
						CommandParam::string('tag', true)
					);
			}

			public function execute(CommandSender $sender, string $label, array $args) : bool
			{
				return true;
			}
		});

		$map->register(new class extends Command {
			public function getBuilder() : CommandBuilder
			{
				return new CommandBuilder('legacy', 'Legacy builder without overloads', '', ['leg']);
			}

			public function execute(CommandSender $sender, string $label, array $args) : bool
			{
				return true;
			}
		});

		$basePacket = AvailableCommandsPacketAssembler::assemble([], [], []);
		$resultPacket = AvailableCommandsBuilder::build(
			$basePacket,
			$map,
			$this->makeSender(true),
			['lobby', 'survival'],
			['Steve', 'Some Player']
		);

		$disassembled = AvailableCommandsPacketDisassembler::disassemble($resultPacket);

		/** @var array<string, list<CommandData>> $byName */
		$byName = [];
		foreach ($disassembled->commandData as $cmd) {
			$byName[$cmd->name][] = $cmd;
		}

		// Commands registered under aliases must not be sent twice.
		self::assertArrayHasKey('manage', $byName);
		self::assertCount(1, $byName['manage']);
		self::assertArrayNotHasKey('mg', $byName);
		self::assertArrayNotHasKey('m', $byName);

		$manage = $byName['manage'][0];
		self::assertNotNull($manage->aliases);
		self::assertSame(['mg', 'm', 'manage'], $manage->aliases->getValues());

		$overloads = $manage->getOverloads();
		self::assertCount(2, $overloads);

		$o0 = $overloads[0]->getParameters();
		self::assertCount(3, $o0);
		self::assertSame('action', $o0[0]->paramName);
		self::assertInstanceOf(CommandHardEnum::class, $o0[0]->enum);
		self::assertSame(['kick', 'ban'], $o0[0]->enum->getValues());
		self::assertFalse($o0[0]->isOptional);

		self::assertSame('target', $o0[1]->paramName);
		self::assertInstanceOf(CommandSoftEnum::class, $o0[1]->enum);
		self::assertSame(['Steve', 'Some Player'], $o0[1]->enum->getValues());

		self::assertSame('reason', $o0[2]->paramName);
		self::assertSame(AvailableCommandsPacket::ARG_TYPE_RAWTEXT, $o0[2]->paramType);
		self::assertTrue($o0[2]->isOptional);

		$o1 = $overloads[1]->getParameters();
		self::assertCount(5, $o1);
		self::assertSame('dest', $o1[0]->paramName);
		self::assertInstanceOf(CommandSoftEnum::class, $o1[0]->enum);
		self::assertSame(['lobby', 'survival'], $o1[0]->enum->getValues());

		self::assertSame(AvailableCommandsPacket::ARG_TYPE_INT, $o1[1]->paramType);
		self::assertSame(AvailableCommandsPacket::ARG_TYPE_FLOAT, $o1[2]->paramType);
		self::assertTrue($o1[2]->isOptional);

		self::assertInstanceOf(CommandHardEnum::class, $o1[3]->enum);
		self::assertSame(['true', 'false'], $o1[3]->enum->getValues());
		self::assertTrue($o1[3]->isOptional);

		self::assertSame(AvailableCommandsPacket::ARG_TYPE_STRING, $o1[4]->paramType);
		self::assertTrue($o1[4]->isOptional);

		// Existing builders without overloads keep the default optional rawtext args parameter.
		self::assertCount(1, $byName['legacy']);
		$legacyOverloads = $byName['legacy'][0]->getOverloads();
		self::assertCount(1, $legacyOverloads);
		self::assertCount(1, $legacyOverloads[0]->getParameters());
		self::assertSame('args', $legacyOverloads[0]->getParameters()[0]->paramName);
		self::assertTrue($legacyOverloads[0]->getParameters()[0]->isOptional);

		// Built in transfer command has server + optional player parameters and is sent once.
		self::assertCount(1, $byName['transfer']);
		self::assertCount(2, $byName['transfer'][0]->getOverloads()[0]->getParameters());
	}

	public function testCommandsFilteredByPermission() : void
	{
		$map = new SimpleCommandMap();
		$basePacket = AvailableCommandsPacketAssembler::assemble([], [], []);
		$resultPacket = AvailableCommandsBuilder::build($basePacket, $map, $this->makeSender(false));
		$disassembled = AvailableCommandsPacketDisassembler::disassemble($resultPacket);

		self::assertSame(0, count($disassembled->commandData));
	}
}
