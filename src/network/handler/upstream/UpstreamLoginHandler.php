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

namespace aquarelay\network\handler\upstream;

use aquarelay\event\default\player\PlayerLoginEvent;
use aquarelay\event\default\player\PlayerPreLoginEvent;
use aquarelay\lang\TranslationFactory;
use aquarelay\network\auth\AuthKey;
use aquarelay\network\auth\LoginVerificationException;
use aquarelay\network\auth\LoginVerifier;
use aquarelay\network\auth\VerifiedIdentity;
use aquarelay\network\PacketHandlingException;
use aquarelay\ProxyServer;
use aquarelay\utils\Colors;
use aquarelay\utils\JWTException;
use aquarelay\utils\JWTUtils;
use aquarelay\utils\LoginData;
use Closure;
use pocketmine\network\mcpe\protocol\LoginPacket;
use pocketmine\network\mcpe\protocol\PlayStatusPacket;
use pocketmine\network\mcpe\protocol\ProtocolInfo;
use pocketmine\network\mcpe\protocol\types\login\AuthenticationInfo;
use pocketmine\network\mcpe\protocol\types\login\AuthenticationType;
use function count;
use function gettype;
use function is_array;
use function is_object;
use function is_string;
use function json_decode;
use function var_export;
use function version_compare;
use const JSON_THROW_ON_ERROR;

class UpstreamLoginHandler extends AbstractUpstreamPacketHandler
{
	private bool $loginReceived = false;

	public function handleLogin(LoginPacket $packet) : bool
	{
		if ($this->loginReceived) {
			throw new PacketHandlingException('The client already sent a login');
		}
		$this->loginReceived = true;

		// 1.26.40 clients announce the 1.26.44 protocol but don't speak it, only the game version tells them apart
		if ($this->session->getProtocolId() === ProtocolInfo::PROTOCOL_1_26_44
			&& version_compare($this->getClientDataString($packet, 'GameVersion'), '1.26.44', '<')
		) {
			$this->session->setProtocolId(ProtocolInfo::PROTOCOL_1_26_40);
		}

		$this->verify(fn() => $this->startVerification($packet));

		return true;
	}

	/**
	 * Tells the player if their login can't be trusted.
	 *
	 * @param Closure() : void $verification
	 */
	private function verify(Closure $verification) : void
	{
		try {
			$verification();
		} catch (LoginVerificationException $e) {
			$this->session->disconnect(TranslationFactory::translate('session.login.decode_error', [$e->getMessage()]), 'Login failed: ' . $e->getMessage());
		}
	}

	private function startVerification(LoginPacket $packet) : void
	{
		$protocol = $this->session->getProtocolId();
		if ($protocol < ProtocolInfo::PROTOCOL_1_21_90) {
			$this->verifyChain($packet, $packet->authInfoJson);

			return;
		}

		$authInfo = $this->parseAuthInfo($packet->authInfoJson);
		// 1.21.90 already has the new format, but the token in it is of no use yet
		$type = $protocol >= ProtocolInfo::PROTOCOL_1_21_93 ? AuthenticationType::tryFrom($authInfo->AuthenticationType) : AuthenticationType::SELF_SIGNED;

		if ($type === AuthenticationType::FULL) {
			$this->verifyIssuedToken($packet, $authInfo->Token);
		} elseif ($type !== AuthenticationType::SELF_SIGNED) {
			throw new LoginVerificationException("Unsupported authentication type $authInfo->AuthenticationType");
		} elseif (($authInfo->Certificate ?? '') !== '') {
			$this->verifyChain($packet, $authInfo->Certificate);
		} else {
			$this->onVerified($packet, (new LoginVerifier())->verifySelfSignedToken($authInfo->Token, $packet->clientDataJwt), $packet->authInfoJson);
		}
	}

	private function verifyIssuedToken(LoginPacket $packet, string $token) : void
	{
		$verifier = new LoginVerifier();
		$keyStore = $this->session->getServer()->getAuthKeyStore();

		$keyStore->requestKey($verifier->getKeyId($token), function (?AuthKey $key) use ($packet, $token, $verifier, $keyStore) : void {
			$this->session->guard(fn() => $this->verify(function () use ($packet, $token, $verifier, $keyStore, $key) : void {
				if ($key === null && $keyStore->hasKeys()) {
					throw new LoginVerificationException('Unknown token key');
				}
				$this->onVerified($packet, $verifier->verifyIssuedToken($token, $key, $packet->clientDataJwt), $packet->authInfoJson);
			}));
		});
	}

	private function verifyChain(LoginPacket $packet, string $chainJson) : void
	{
		try {
			$data = json_decode($chainJson, true, flags: JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			throw PacketHandlingException::wrap($e, 'Error parsing certificate chain');
		}
		$chain = is_array($data) ? $data['chain'] ?? null : null;
		if (!is_array($chain)) {
			throw new PacketHandlingException('Expected "chain" to be a list in the certificate chain');
		}
		// these versions sign in with a token, a chain is only left for players who are not signed in
		if ($this->session->getProtocolId() >= ProtocolInfo::PROTOCOL_1_21_93 && count($chain) !== 1) {
			throw new PacketHandlingException('Expected exactly one certificate in self-signed certificate chain, got ' . count($chain));
		}

		$this->onVerified($packet, (new LoginVerifier())->verifyChain($chain, $packet->clientDataJwt), $chainJson);
	}

	private function onVerified(LoginPacket $packet, VerifiedIdentity $identity, string $chainJson) : void
	{
		$this->checkPublicKey($identity->publicKey);

		if (!$identity->authenticated && $this->session->getServer()->getConfig()->getGameSettings()->getXboxAuth()) {
			$this->session->disconnect(TranslationFactory::translate('session.login.failed'), 'Not signed in to Xbox Live');

			return;
		}
		if (!$this->makeRoom($identity)) {
			return;
		}

		$loginData = new LoginData(
			username: $identity->username,
			uuid: $identity->uuid,
			xuid: $identity->xuid,
			chainData: json_decode($chainJson, true),
			clientData: $packet->clientDataJwt,
			protocolVersion: $packet->protocol,
			publicKey: $identity->publicKey,
			authenticated: $identity->authenticated,
			serverAddress: $this->getOptionalClientDataString($packet, 'ServerAddress')
		);

		$preLoginEvent = new PlayerPreLoginEvent($this->session, $loginData, TranslationFactory::translate('player.disconnect.default'));
		$preLoginEvent->call();
		if ($preLoginEvent->isCancelled()) {
			$this->session->disconnect($preLoginEvent->getKickReason(), 'Cancelled by PlayerPreLoginEvent');

			return;
		}

		$this->session->getLogger()->info("Player: " . Colors::AQUA . $identity->username);
		$this->session->setUsername($identity->username);
		$this->session->getLogger()->setPrefix("NetworkSession: " . $this->session->getDisplayName());

		$player = $this->session->getServer()->getPlayerManager()->createPlayer($this->session, $loginData, $packet);
		$this->session->setPlayer($player);

		$loginEvent = new PlayerLoginEvent($player, TranslationFactory::translate('player.disconnect.default'));
		$loginEvent->call();
		if ($loginEvent->isCancelled()) {
			$this->session->disconnect($loginEvent->getKickReason(), 'Cancelled by PlayerLoginEvent');

			return;
		}

		// NetherNet has an encrypted connection already
		if (!$this->session->isNetherNet() && $this->session->getServer()->getConfig()->getNetworkSettings()->isEncryptionEnabled()) {
			$this->session->startEncryption($identity->publicKey);
		} else {
			$this->session->onClientLoginSuccess();
		}
	}

	/**
	 * Returns false if the player was turned away, because the proxy is full or somebody is already online as them.
	 */
	private function makeRoom(VerifiedIdentity $identity) : bool
	{
		$server = $this->session->getServer();

		foreach ($server->getPlayerManager()->findByIdentity($identity->username, $identity->uuid) as $other) {
			// anybody can claim any name without Xbox Live, so that must not be enough to kick somebody. The same
			// address is most likely a player who lost the connection and is back before the old one timed out
			if (!$identity->authenticated && $other->getNetworkSession()->getAddress() !== $this->session->getAddress()) {
				$this->session->disconnect(TranslationFactory::translate('session.login.already_online'), 'Already online');

				return false;
			}
			$other->getNetworkSession()->disconnect(TranslationFactory::translate('session.login.other_location'), 'Logged in from another location');
		}

		if ($server->getOnlinePlayerCount() >= $server->getMaxPlayers()) {
			$this->session->rejectLogin(PlayStatusPacket::LOGIN_FAILED_SERVER_FULL, 'The proxy is full');

			return false;
		}

		return true;
	}

	/**
	 * A login captured somewhere else can't be replayed over NetherNet, the client already proved which key it owns.
	 *
	 * @throws PacketHandlingException
	 */
	private function checkPublicKey(string $publicKey) : void
	{
		$expected = $this->session->getAuthenticatedPublicKey();
		if ($expected !== null && $publicKey !== $expected) {
			throw new PacketHandlingException('The login key does not match the key of the connection');
		}
	}

	/**
	 * @throws PacketHandlingException
	 */
	private function getClientDataString(LoginPacket $packet, string $name) : string
	{
		try {
			[, $clientData] = JWTUtils::parse($packet->clientDataJwt);
		} catch (JWTException $e) {
			throw PacketHandlingException::wrap($e, 'Error parsing client data');
		}
		$value = $clientData[$name] ?? null;
		if (!is_string($value)) {
			throw new PacketHandlingException("Expected \"$name\" to be a string in the client data");
		}

		return $value;
	}

	private function getOptionalClientDataString(LoginPacket $packet, string $name) : string
	{
		try {
			[, $clientData] = JWTUtils::parse($packet->clientDataJwt);
		} catch (JWTException) {
			return '';
		}
		$value = $clientData[$name] ?? null;

		return is_string($value) ? $value : '';
	}

	/**
	 * @throws PacketHandlingException
	 */
	protected function parseAuthInfo(string $authInfo) : AuthenticationInfo
	{
		try {
			$authInfoJson = json_decode($authInfo, associative: false, flags: JSON_THROW_ON_ERROR);
		} catch (\JsonException $e) {
			throw PacketHandlingException::wrap($e);
		}
		if (!is_object($authInfoJson)) {
			throw new PacketHandlingException('Unexpected type for auth info data: ' . gettype($authInfoJson) . ', expected object');
		}

		$mapper = $this->defaultJsonMapper('Root authentication info JSON');

		try {
			$clientData = $mapper->map($authInfoJson, new AuthenticationInfo());
		} catch (\JsonMapper_Exception $e) {
			throw PacketHandlingException::wrap($e);
		}

		return $clientData;
	}

	private function defaultJsonMapper(string $logContext) : \JsonMapper
	{
		$mapper = new \JsonMapper();
		$mapper->bExceptionOnMissingData = true;
		$mapper->undefinedPropertyHandler = $this->warnUndefinedJsonPropertyHandler($logContext);
		$mapper->bStrictObjectTypeChecking = true;
		$mapper->bEnforceMapType = false;

		return $mapper;
	}

	/**
	 * @phpstan-return Closure(object, string, mixed) : void
	 */
	private function warnUndefinedJsonPropertyHandler(string $context) : Closure
	{
		return fn (object $object, string $name, mixed $value) => ProxyServer::getInstance()->getLogger()->warning(
			"{$context}: Unexpected JSON property for " . (new \ReflectionClass($object))->getShortName() . ': ' . $name . ' = ' . var_export($value, return: true)
		);
	}
}
