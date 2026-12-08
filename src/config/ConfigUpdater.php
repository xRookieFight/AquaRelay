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

namespace aquarelay\config;

use aquarelay\utils\InstanceTrait;
use Symfony\Component\Yaml\Yaml;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_pop;
use function basename;
use function bin2hex;
use function chmod;
use function count;
use function dirname;
use function explode;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function fileperms;
use function implode;
use function in_array;
use function is_array;
use function ltrim;
use function preg_match;
use function random_bytes;
use function rename;
use function rtrim;
use function str_repeat;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;
use function trim;
use function unlink;
use const DIRECTORY_SEPARATOR;
use const LOCK_EX;

class ConfigUpdater
{
	use InstanceTrait;

	public const CONFIG_VERSION = 8;

	/**
	 * Dot separated paths whose map entries are user defined and must never receive
	 * example entries merged from the default config.
	 *
	 * @var list<string>
	 */
	private const USER_DEFINED_MAPS = [
		'server-settings.servers',
		'server-settings.groups',
		'server-settings.forced-hosts',
		'permissions',
		'permissions.groups',
		'permissions.players',
	];

	public function isUpToDate(int $configVersion) : bool
	{
		return $configVersion >= self::CONFIG_VERSION;
	}

	/**
	 * Backs up the existing config file, merges missing keys from the default config
	 * without overwriting user values or merging examples into user maps, and writes atomically.
	 *
	 * @return string|null Path to the backup file if one was created
	 */
	public function update(string $file, string $path) : ?string
	{
		$defaultFile = rtrim($path, '/\\') . DIRECTORY_SEPARATOR . 'config.yml';
		$defaultRaw = file_get_contents($defaultFile);
		if ($defaultRaw === false) {
			throw new ConfigException("Failed to read default configuration file at {$defaultFile}");
		}

		if (!file_exists($file)) {
			$this->writeAtomically($file, $defaultRaw);
			return null;
		}

		$oldRaw = file_get_contents($file);
		if ($oldRaw === false) {
			throw new ConfigException("Failed to read existing configuration file at {$file}");
		}

		$backupPath = $this->createBackup($file, $oldRaw);

		$defaultParsed = Yaml::parse($defaultRaw);
		$userParsed = Yaml::parse($oldRaw);

		$defaults = is_array($defaultParsed) ? $defaultParsed : [];
		$user = is_array($userParsed) ? $userParsed : [];

		$merged = $this->mergeArrays($defaults, $user);
		$rendered = $this->renderWithComments($defaultRaw, $merged);

		$this->writeAtomically($file, $rendered);

		return $backupPath;
	}

	/**
	 * Recursively adds missing keys from $defaults into $user while preserving all user values
	 * and leaving user defined maps untouched.
	 *
	 * @param array<mixed> $defaults
	 * @param array<mixed> $user
	 *
	 * @return array<mixed>
	 */
	public function mergeArrays(array $defaults, array $user, string $prefix = '') : array
	{
		$result = [];

		foreach ($defaults as $key => $defaultValue) {
			$strKey = (string) $key;
			$path = $prefix === '' ? $strKey : $prefix . '.' . $strKey;

			if ($path === 'config-version') {
				$result[$key] = $defaultValue;
				continue;
			}

			if (!array_key_exists($key, $user)) {
				$result[$key] = $defaultValue;
				continue;
			}

			$userValue = $user[$key];

			if (in_array($path, self::USER_DEFINED_MAPS, true)) {
				$result[$key] = $userValue;
				continue;
			}

			if (
				is_array($defaultValue) &&
				is_array($userValue) &&
				$defaultValue !== [] &&
				!array_is_list($defaultValue) &&
				($userValue === [] || !array_is_list($userValue))
			) {
				$result[$key] = $this->mergeArrays($defaultValue, $userValue, $path);
				continue;
			}

			$result[$key] = $userValue;
		}

		foreach ($user as $key => $userValue) {
			if (!array_key_exists($key, $result)) {
				$result[$key] = $userValue;
			}
		}

		return $result;
	}

	private function createBackup(string $file, string $content) : string
	{
		$backupPath = $file . '.bak';
		if (file_exists($backupPath)) {
			$index = 1;
			while (file_exists($file . '.bak.' . $index)) {
				++$index;
			}
			$backupPath = $file . '.bak.' . $index;
		}

		$this->writeAtomically($backupPath, $content);

		return $backupPath;
	}

	private function writeAtomically(string $targetPath, string $content) : void
	{
		$dir = dirname($targetPath);
		$tmpPath = $dir . DIRECTORY_SEPARATOR . '.' . basename($targetPath) . '.tmp.' . bin2hex(random_bytes(6));

		if (file_put_contents($tmpPath, $content, LOCK_EX) === false) {
			throw new ConfigException("Failed to write temporary configuration file at {$tmpPath}");
		}

		if (file_exists($targetPath)) {
			$perms = @fileperms($targetPath);
			if ($perms !== false) {
				@chmod($tmpPath, $perms & 0o777);
			}
		}

		if (!@rename($tmpPath, $targetPath)) {
			@unlink($tmpPath);
			throw new ConfigException("Failed to atomically replace configuration file at {$targetPath}");
		}
	}

	/**
	 * Renders merged configuration data using the default file as a comment template.
	 * Falls back to plain YAML dump if the rendered output does not round trip identically.
	 *
	 * @param array<mixed> $merged
	 */
	private function renderWithComments(string $defaultRaw, array $merged) : string
	{
		$rendered = $this->applyTemplate($defaultRaw, $merged);

		try {
			$reparsed = Yaml::parse($rendered);
			if (is_array($reparsed) && $this->arraysEquivalent($merged, $reparsed)) {
				return $rendered;
			}
		} catch (\Throwable) {
			// Fall back to canonical YAML dump below.
		}

		return Yaml::dump($merged, 6, 2);
	}

	/**
	 * @param array<mixed> $merged
	 */
	private function applyTemplate(string $defaultRaw, array $merged) : string
	{
		$lines = explode("\n", str_replace("\r\n", "\n", $defaultRaw));
		$output = [];
		/** @var list<array{indent: int, key: string, emitted: array<string, true>}> $stack */
		$stack = [];
		/** @var array<string, true> $rootEmitted */
		$rootEmitted = [];
		$skipDeeperThan = null;

		foreach ($lines as $line) {
			$trimmed = trim($line);
			$indent = strlen($line) - strlen(ltrim($line, ' '));

			if ($skipDeeperThan !== null) {
				if ($trimmed === '' || $indent > $skipDeeperThan) {
					continue;
				}
				$skipDeeperThan = null;
			}

			if ($trimmed === '' || str_starts_with($trimmed, '#')) {
				$output[] = $line;
				continue;
			}

			if (preg_match('/^( *)([A-Za-z0-9_.-]+|"[^"]+")\s*:(.*)$/', $line, $matches) !== 1) {
				$output[] = $line;
				continue;
			}

			$indentStr = $matches[1];
			$rawKey = $matches[2];
			$key = trim($rawKey, '"');
			$rest = $matches[3];

			while ($stack !== [] && $stack[count($stack) - 1]['indent'] >= $indent) {
				$popped = array_pop($stack);
				$this->flushExtraKeys($output, $merged, $stack, $popped);
			}

			$pathParts = [];
			foreach ($stack as $frame) {
				$pathParts[] = $frame['key'];
			}
			$pathParts[] = $key;
			$fullPath = implode('.', $pathParts);

			if ($stack === []) {
				$rootEmitted[$key] = true;
			} else {
				$stack[count($stack) - 1]['emitted'][$key] = true;
			}

			[$exists, $value] = $this->getValueAtPath($merged, $pathParts);
			if (!$exists) {
				$skipDeeperThan = $indent;
				continue;
			}

			[$valuePart, $inlineComment] = $this->splitValueAndComment($rest);
			$hasTemplateInlineValue = trim($valuePart) !== '';

			$isStructuredPermissions = $fullPath === 'permissions' && $this->isStructuredPermissionsMap($value);
			$isOpaqueBlock = in_array($fullPath, self::USER_DEFINED_MAPS, true) && !$isStructuredPermissions;

			if ($isOpaqueBlock) {
				$this->emitBlockOrInline($output, $indentStr, $rawKey, $value, $inlineComment, $valuePart);
				$skipDeeperThan = $indent;
				continue;
			}

			if (is_array($value)) {
				if (!$hasTemplateInlineValue && $value !== [] && !array_is_list($value)) {
					$output[] = $line;
					$stack[] = [
						'indent' => $indent,
						'key' => $key,
						'emitted' => [],
					];
					continue;
				}

				$this->emitBlockOrInline($output, $indentStr, $rawKey, $value, $inlineComment, $valuePart);
				$skipDeeperThan = $indent;
				continue;
			}

			$formatted = Yaml::dump($value, 0);
			$output[] = $indentStr . $rawKey . ': ' . $formatted . $inlineComment;
		}

		while ($stack !== []) {
			$popped = array_pop($stack);
			$this->flushExtraKeys($output, $merged, $stack, $popped);
		}

		foreach ($merged as $key => $value) {
			$strKey = (string) $key;
			if (isset($rootEmitted[$strKey])) {
				continue;
			}
			$dumped = rtrim(Yaml::dump([$strKey => $value], 6, 2), "\n");
			$output[] = $dumped;
		}

		return implode("\n", $output);
	}

	/**
	 * @param list<string>                                                      $output
	 * @param array<mixed>                                                      $merged
	 * @param list<array{indent: int, key: string, emitted: array<string, true>}> $parentStack
	 * @param array{indent: int, key: string, emitted: array<string, true>}     $popped
	 */
	private function flushExtraKeys(array &$output, array $merged, array $parentStack, array $popped) : void
	{
		$pathParts = [];
		foreach ($parentStack as $frame) {
			$pathParts[] = $frame['key'];
		}
		$pathParts[] = $popped['key'];

		[$exists, $section] = $this->getValueAtPath($merged, $pathParts);
		if (!$exists || !is_array($section)) {
			return;
		}

		$childIndent = str_repeat(' ', $popped['indent'] + 2);
		foreach ($section as $k => $v) {
			$strK = (string) $k;
			if (isset($popped['emitted'][$strK])) {
				continue;
			}
			$dumped = rtrim(Yaml::dump([$strK => $v], 6, 2), "\n");
			foreach (explode("\n", $dumped) as $subLine) {
				$output[] = $childIndent . $subLine;
			}
		}
	}

	/**
	 * @param list<string> $output
	 */
	private function emitBlockOrInline(
		array &$output,
		string $indentStr,
		string $rawKey,
		mixed $value,
		string $inlineComment,
		string $templateValuePart
	) : void {
		if (!is_array($value)) {
			$output[] = $indentStr . $rawKey . ': ' . Yaml::dump($value, 0) . $inlineComment;
			return;
		}

		if ($value === []) {
			$emptyToken = trim($templateValuePart) === '[]' ? '[]' : '{}';
			$output[] = $indentStr . $rawKey . ': ' . $emptyToken . $inlineComment;
			return;
		}

		if (array_is_list($value) && $this->isScalarList($value) && trim($templateValuePart) !== '') {
			$output[] = $indentStr . $rawKey . ': ' . Yaml::dump($value, 0) . $inlineComment;
			return;
		}

		$output[] = $indentStr . $rawKey . ':' . $inlineComment;
		$childIndent = $indentStr . '  ';
		$dumped = rtrim(Yaml::dump($value, 6, 2), "\n");
		foreach (explode("\n", $dumped) as $subLine) {
			$output[] = $childIndent . $subLine;
		}
	}

	/**
	 * @param array<mixed> $value
	 */
	private function isScalarList(array $value) : bool
	{
		foreach ($value as $item) {
			if (is_array($item)) {
				return false;
			}
		}
		return true;
	}

	private function isStructuredPermissionsMap(mixed $value) : bool
	{
		if (!is_array($value) || $value === [] || array_is_list($value)) {
			return false;
		}

		foreach (array_keys($value) as $k) {
			if (!in_array((string) $k, ['default-group', 'groups', 'players'], true)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @return array{string, string} [valuePart, inlineCommentIncludingLeadingSpace]
	 */
	private function splitValueAndComment(string $rest) : array
	{
		$inSingle = false;
		$inDouble = false;
		$len = strlen($rest);

		for ($i = 0; $i < $len; ++$i) {
			$ch = $rest[$i];
			if ($inDouble) {
				if ($ch === '\\' && $i + 1 < $len) {
					++$i;
				} elseif ($ch === '"') {
					$inDouble = false;
				}
			} elseif ($inSingle) {
				if ($ch === "'") {
					$inSingle = false;
				}
			} elseif ($ch === '"') {
				$inDouble = true;
			} elseif ($ch === "'") {
				$inSingle = true;
			} elseif ($ch === '#' && ($i === 0 || $rest[$i - 1] === ' ' || $rest[$i - 1] === "\t")) {
				$valuePart = rtrim(substr($rest, 0, $i));
				$commentPart = substr($rest, $i);
				return [$valuePart, ' ' . $commentPart];
			}
		}

		return [$rest, ''];
	}

	/**
	 * @param array<mixed> $data
	 * @param list<string> $path
	 *
	 * @return array{bool, mixed}
	 */
	private function getValueAtPath(array $data, array $path) : array
	{
		$current = $data;
		foreach ($path as $segment) {
			if (!is_array($current) || !array_key_exists($segment, $current)) {
				return [false, null];
			}
			$current = $current[$segment];
		}

		return [true, $current];
	}

	/**
	 * @param array<mixed> $a
	 * @param array<mixed> $b
	 */
	private function arraysEquivalent(array $a, array $b) : bool
	{
		if (count($a) !== count($b)) {
			return false;
		}

		foreach ($a as $key => $val) {
			if (!array_key_exists($key, $b)) {
				return false;
			}
			$other = $b[$key];
			if (is_array($val) && is_array($other)) {
				if (!$this->arraysEquivalent($val, $other)) {
					return false;
				}
			} elseif ($val !== $other) {
				return false;
			}
		}

		return true;
	}
}
