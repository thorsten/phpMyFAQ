<?php

/**
 * Manages user authentication via WebAuthn.
 *
 * This Source Code Form is subject to the terms of the Mozilla Public License,
 * v. 2.0. If a copy of the MPL was not distributed with this file, You can
 * obtain one at https://mozilla.org/MPL/2.0/.
 *
 * @package   phpMyFAQ
 * @author    Thorsten Rinne <thorsten@phpmyfaq.de>
 * @copyright 2024-2026 phpMyFAQ Team
 * @license   https://www.mozilla.org/MPL/2.0/ Mozilla Public License Version 2.0
 * @link      https://www.phpmyfaq.de
 * @since     2024-09-07
 */

declare(strict_types=1);

namespace phpMyFAQ\Auth;

use CBOR\CBOREncoder;
use phpMyFAQ\Auth;
use phpMyFAQ\Auth\WebAuthn\PublicKeyConverter;
use phpMyFAQ\Auth\WebAuthn\RelyingPartyOrigin;
use phpMyFAQ\Auth\WebAuthn\SignatureCounter;
use phpMyFAQ\Auth\WebAuthn\WebAuthnUser;
use phpMyFAQ\Configuration;
use phpMyFAQ\Core\Exception;
use phpMyFAQ\Core\Json;
use phpMyFAQ\Utils;
use Random\RandomException;
use stdClass;
use Symfony\Component\HttpFoundation\Session\Session;

class AuthWebAuthn extends Auth
{
    private string $appId;

    private const int ES256 = -7;

    private const int RS256 = -257;

    private const string DECOY_SECRET_KEY = 'security.webAuthnDecoySecret';

    /** Shortest DER encoding of an ECDSA signature: a sequence of two one-byte integers. */
    private const int MINIMUM_SIGNATURE_LENGTH = 8;

    /** Authenticator data flag: the user was present (touched the authenticator). */
    private const int FLAG_USER_PRESENT = 0x01;

    /** Authenticator data flag: attested credential data (credential ID and public key) is included. */
    private const int FLAG_ATTESTED_CREDENTIAL_DATA = 0x40;

    /** Authenticator data is the RP ID hash (32 bytes), the flags (1 byte) and the signature counter (4 bytes). */
    private const int AUTHENTICATOR_DATA_MINIMUM_LENGTH = 37;

    public function __construct(Configuration $configuration)
    {
        parent::__construct($configuration);

        $this->setAppId(Utils::getHostFromUrl($configuration->getDefaultUrl()) ?? '');
    }

    /**
     * Generate a challenge ready for registering a hardware key, fingerprint or whatever
     *
     * @return array<string, array<string, array|int|null>|string>
     * @throws RandomException
     */
    public function prepareChallengeForRegistration(string $username, string $userId): array
    {
        $challenge = random_bytes(16);

        // Convert the challenge to an array of bytes
        $challengeArray = $this->stringToArray($challenge);

        // Prepare user information
        $user = [
            'name' => $username,
            'displayName' => $username,
            'id' => $this->stringToArray($userId),
        ];

        // Prepare relying party (rp) information
        $relyingParty = [
            'name' => $this->appId,
        ];

        // Set the 'id' field if not running on localhost
        if (!str_contains($this->appId, 'localhost')) {
            $relyingParty['id'] = $this->appId;
        }

        // Prepare public key credential parameters
        $pubKeyCredParams = [
            [
                'alg' => self::ES256,
                'type' => 'public-key',
            ],
            [
                'alg' => self::RS256,
                'type' => 'public-key',
            ],
        ];

        // Prepare authenticator selection criteria
        $authSelection = [
            'requireResidentKey' => false,
            'userVerification' => 'preferred',
        ];

        // Prepare extensions
        $extensions = [
            'exts' => true,
        ];

        // Build the publicKey object
        $publicKey = [
            'challenge' => $challengeArray,
            'user' => $user,
            'rp' => $relyingParty,
            'pubKeyCredParams' => $pubKeyCredParams,
            'authenticatorSelection' => $authSelection,
            'attestation' => null,
            'timeout' => 60_000,
            'excludeCredentials' => [],
            'extensions' => $extensions,
        ];

        // Base64 URL-encode the challenge for later verification
        $b64challenge = rtrim(
            string: strtr(string: base64_encode(string: $challenge), from: '+/', to: '-_'),
            characters: '=',
        );

        // Return the prepared data
        return [
            'publicKey' => $publicKey,
            'b64challenge' => $b64challenge,
        ];
    }

    /**
     * Store the WebAuth user information in the session
     */
    public function storeUserInSession(WebAuthnUser $webAuthnUser): void
    {
        $session = new Session();
        $session->set('webauthn', $webAuthnUser);
    }

    /**
     * Get the WebAuth user information from the session
     */
    public function getUserFromSession(): ?WebAuthnUser
    {
        $session = new Session();
        $webAuthnUser = $session->get('webauthn');

        return $webAuthnUser instanceof WebAuthnUser ? $webAuthnUser : null;
    }

    /**
     * Registers a new key for a user, requires info from the hardware via JavaScript given below and returns a modified
     * user's webauthn field in your database
     *
     * @param string $info Info provided by the key
     * @param string $userWebAuthn The existing WebAuthn field for the user
     * @param string $expectedChallenge The b64 challenge issued for this ceremony by
     *   prepareChallengeForRegistration(), as persisted on the session-bound WebAuthnUser
     * @throws Exception
     * @throws \Exception
     */
    public function register(string $info, string $userWebAuthn, string $expectedChallenge): string
    {
        $info = html_entity_decode($info);
        $info = Json::decodeObject($info);

        if ($info === null) {
            throw new Exception('info is not properly JSON encoded');
        }

        $response = $info->response ?? null;
        if (!$response instanceof stdClass || ($response->attestationObject ?? null) === null) {
            throw new Exception('no attestationObject in info');
        }

        if (($info->rawId ?? null) === null || $info->rawId === []) {
            throw new Exception('no rawId in info');
        }

        // The ceremony has no attestation signature to bind the response to the challenge
        // (fmt=none/packed without a verified cert), so the only proof this was a genuine
        // registration and not a forged HTTP request is the one-time challenge minted by
        // prepareChallengeForRegistration() and matched here.
        $clientDataObject = $response->clientDataJSON ?? null;
        if (!$clientDataObject instanceof stdClass) {
            throw new Exception('no clientDataJSON in info');
        }

        $presentedChallenge = $clientDataObject->challenge ?? null;
        if (
            $expectedChallenge === ''
            || !is_string($presentedChallenge)
            || !hash_equals($expectedChallenge, $presentedChallenge)
        ) {
            throw new Exception('Challenge mismatch');
        }

        $clientType = is_string($clientDataObject->type ?? null) ? $clientDataObject->type : '';
        if ($clientType !== 'webauthn.create') {
            throw new Exception(sprintf("Type mismatch for '%s'", $clientType));
        }

        $clientOrigin = is_string($clientDataObject->origin ?? null) ? $clientDataObject->origin : '';
        if (!$this->relyingPartyOrigin()->matches($clientOrigin)) {
            throw new Exception(sprintf("Origin mismatch for '%s'", $clientOrigin));
        }

        $attestationString = $this->byteString($response->attestationObject);
        $attestationObject = (object) CBOREncoder::decode($attestationString);

        if (($attestationObject->fmt ?? '') === '') {
            throw new Exception('Cannot decode key for format');
        }

        if (($attestationObject->authData ?? null) === null) {
            throw new Exception('Cannot decode key for authentication data');
        }

        $authData = $attestationObject->authData;
        if (!is_object($authData) || !method_exists($authData, 'get_byte_string')) {
            throw new Exception('Cannot decode key for authentication data');
        }

        $byteString = (string) $authData->get_byte_string();

        if ($attestationObject->fmt === 'fido-u2f') {
            throw new Exception('Cannot decode FIDO format responses');
        }

        if ($attestationObject->fmt !== 'none' && $attestationObject->fmt !== 'packed') {
            throw new Exception('Cannot decode key for format if not none or packed');
        }

        $rpIdHash = substr(string: $byteString, offset: 0, length: 32);
        $flags = ord(substr(string: $byteString, offset: 32, length: 1)[0]);

        $hashId = hash(algo: 'sha256', data: $this->appId, binary: true);
        if ($hashId !== $rpIdHash) {
            throw new Exception('Cannot decode key as RP ID hash does not match');
        }

        // Both are required: a registration without user presence is not a ceremony the user
        // took part in, and without attested credential data there is no key to read below.
        $requiredFlags = self::FLAG_USER_PRESENT | self::FLAG_ATTESTED_CREDENTIAL_DATA;
        if (($flags & $requiredFlags) !== $requiredFlags) {
            throw new Exception('Cannot decode key as flags are not correct');
        }

        $credIdLen = (ord($byteString[53]) << 8) + ord($byteString[54]);
        $credId = substr(string: $byteString, offset: 55, length: $credIdLen);

        $cborPubKey = substr(string: $byteString, offset: 55 + $credIdLen);

        $keyBytes = PublicKeyConverter::fromCoseToPkcs($cborPubKey);

        if (is_null($keyBytes)) {
            $credIdLen = (ord($byteString[38]) << 8) + ord($byteString[39]);
            $credId = substr(string: $byteString, offset: 40, length: $credIdLen);
            $cborPubKey = substr(string: $byteString, offset: 40 + $credIdLen);
            $keyBytes = PublicKeyConverter::fromCoseToPkcs($cborPubKey);
            if (is_null($keyBytes)) {
                throw new Exception('Cannot decode key for key bytes');
            }
        }

        $rawId = $this->byteString($info->rawId);
        if ($credId !== $rawId) {
            throw new Exception('Cannot decode key for credId');
        }

        $publicKey = new stdClass();
        $publicKey->key = $keyBytes;
        $publicKey->id = $info->rawId;
        // Lets the owner tell the passkeys apart when listing them.
        $publicKey->created = time();
        // Baseline for the cloned-authenticator check in authenticate().
        $publicKey->counter = SignatureCounter::fromAuthenticatorData($byteString)->value;

        if ($userWebAuthn === '' || $userWebAuthn === '0') {
            return (string) json_encode([$publicKey]);
        }

        $existingKeys = Json::decodeList($userWebAuthn) ?? [];

        $found = false;
        foreach ($existingKeys as $key) {
            if (!$key instanceof stdClass) {
                continue;
            }

            if ($this->idList($key->id) !== $this->idList($publicKey->id)) {
                continue;
            }

            $key->key = $publicKey->key;
            $key->counter = $publicKey->counter;
            $found = true;
            break;
        }

        if (!$found) {
            array_unshift($existingKeys, $publicKey);
        }

        return (string) json_encode($existingKeys);
    }

    /**
     * Generates a new key string for the physical key, fingerprint reader, or whatever to respond to on login.
     * You should store the revised $userWebAuthn back to your database after calling this function
     * (to avoid replay attacks)
     *
     * @param string $userWebAuthn the existing webauthn field for the user from your database
     * @param string $login the login the request asked for; seeds the decoy credential returned
     *   when there are no stored keys, so the decoy is stable per login
     * @throws RandomException
     */
    public function prepareForLogin(string &$userWebAuthn, string $login = ''): stdClass
    {
        $allow = new stdClass();
        $allow->type = 'public-key';
        $allow->transports = ['usb', 'nfc', 'ble', 'internal'];
        $allow->id = null;

        $allows = [];

        $challengeBytes = random_bytes(16);
        $challengeB64 = rtrim(
            string: strtr(string: base64_encode(string: $challengeBytes), from: '+/', to: '-_'),
            characters: '=',
        );

        if ($userWebAuthn !== '' && $userWebAuthn !== '0') {
            $storedKeys = Json::decodeList($userWebAuthn);
            if ($storedKeys !== null) {
                foreach ($storedKeys as $key) {
                    if (!$key instanceof stdClass) {
                        continue;
                    }

                    $allow->id = $key->id;
                    $allows[] = clone $allow;
                    $key->challenge = $challengeB64;
                }

                $userWebAuthn = (string) json_encode($storedKeys);
            }
        }

        if ($userWebAuthn === '' || $userWebAuthn === '0') {
            // Decoy credential for accounts without a passkey and for unknown logins. It has to be
            // stable across requests like a real credential ID, otherwise comparing two responses
            // tells an unauthenticated caller whether the login exists. It is keyed with a random
            // per-installation secret so it cannot be precomputed and told apart from a real ID.
            $allow->id = $this->stringToArray($this->decoyCredentialId($login));
            $allows[] = clone $allow;
        }

        /* generate key request */
        $publicKey = new stdClass();
        $publicKey->challenge = $this->stringToArray($challengeBytes);
        $publicKey->timeout = 60_000;
        $publicKey->allowCredentials = $allows;
        $publicKey->userVerification = 'preferred';
        $publicKey->rpId = str_replace(search: 'https://', replace: '', subject: $this->appId);

        return $publicKey;
    }

    /**
     * Validates a response for login or 2FA, requires info from the hardware via JavaScript given below.
     *
     * @param string $userWebAuthn the existing webauthn field for the user
     * @throws Exception
     */
    public function authenticate(stdClass $info, string &$userWebAuthn): bool
    {
        $storedKeys = $userWebAuthn === '' || $userWebAuthn === '0' ? [] : Json::decodeList($userWebAuthn) ?? [];

        $response = $info->response ?? null;
        if (!$response instanceof stdClass) {
            throw new Exception('No response in info');
        }

        // Everything the relying party verifies has to be read out of the clientDataJSON the
        // authenticator actually signed over. The pre-parsed `clientData` object the client sends
        // alongside it is unsigned, so an attacker replaying an assertion can put anything there.
        $clientDataJson = $this->byteString($response->clientDataJSONarray ?? null);
        $clientDataObject = $this->decodeSignedClientData($clientDataJson);

        $rawIdList = $this->idList($info->rawId ?? null);

        $key = null;
        foreach ($storedKeys as $webAuthnKey) {
            if (!$webAuthnKey instanceof stdClass) {
                continue;
            }

            if ($this->idList($webAuthnKey->id) !== $rawIdList) {
                continue;
            }

            $key = $webAuthnKey;
            break;
        }

        if ($key === null) {
            throw new Exception('No key with ID ' . $rawIdList);
        }

        // A key only carries a challenge between prepareForLogin() and the login that consumes it.
        // No pending challenge means this assertion answers nothing we asked for, so it is either a
        // replay or a login that never started: fail closed.
        $storedChallenge = $key->challenge ?? null;
        if (!is_string($storedChallenge) || $storedChallenge === '') {
            throw new Exception('You cannot use the same login more than once');
        }

        $presentedChallenge = $clientDataObject->challenge ?? null;
        if (!is_string($presentedChallenge) || !hash_equals($storedChallenge, $presentedChallenge)) {
            throw new Exception('Challenge mismatch');
        }

        foreach ($storedKeys as $webAuthnKey) {
            if (!$webAuthnKey instanceof stdClass) {
                continue;
            }

            $webAuthnKey->challenge = '';
        }

        $userWebAuthn = (string) json_encode($storedKeys);

        $clientOrigin = is_string($clientDataObject->origin ?? null) ? $clientDataObject->origin : '';
        if (!$this->relyingPartyOrigin()->matches($clientOrigin)) {
            throw new Exception(sprintf("Origin mismatch for '%s'", $clientOrigin));
        }

        $clientType = is_string($clientDataObject->type ?? null) ? $clientDataObject->type : '';
        if ($clientType !== 'webauthn.get') {
            throw new Exception(sprintf("Type mismatch for '%s'", $clientType));
        }

        $authDataString = $this->byteString($response->authenticatorData ?? null);
        if (strlen($authDataString) < self::AUTHENTICATOR_DATA_MINIMUM_LENGTH) {
            throw new Exception('Cannot decode key response for authenticator data');
        }

        $rpIdHash = substr(string: $authDataString, offset: 0, length: 32);
        $flags = ord(substr(string: $authDataString, offset: 32, length: 1)[0]);
        $counter = substr(string: $authDataString, offset: 33, length: 4);

        $hashId = hash(algo: 'sha256', data: $this->appId, binary: true);
        if ($hashId !== $rpIdHash) {
            throw new Exception('Cannot decode key response for RP ID hash');
        }

        if (($flags & self::FLAG_USER_PRESENT) !== self::FLAG_USER_PRESENT) {
            throw new Exception('Cannot decode key response (2c)');
        }

        $signedData = $hashId . chr($flags) . $counter . hash(algo: 'sha256', data: $clientDataJson, binary: true);

        /** @var mixed $signatureBytes */
        $signatureBytes = $response->signature ?? null;
        // Only reject what cannot be a signature at all. An ES256 signature is a DER sequence
        // of two integers whose length varies (usually 70 to 72 bytes, less whenever r or s
        // starts with zero bytes); eight bytes is the smallest such structure. Whether the
        // signature is valid is for openssl_verify() to decide.
        if (!is_array($signatureBytes) || count($signatureBytes) < self::MINIMUM_SIGNATURE_LENGTH) {
            throw new Exception('Cannot decode key response (3)');
        }

        $signature = $this->arrayToString($signatureBytes);

        $publicKeyPem = (string) $key->key;

        // A corrupt stored key makes openssl_verify() emit a warning on top of returning -1;
        // the failure is reported through the exception below instead.
        set_error_handler(static fn(): bool => true);
        try {
            $verificationResult = openssl_verify($signedData, $signature, $publicKeyPem, OPENSSL_ALGO_SHA256);
        } finally {
            restore_error_handler();
        }

        if ($verificationResult === 1) {
            // Only a counter covered by a valid signature is compared and stored; the caller
            // persists $userWebAuthn, which now carries it.
            $this->advanceSignatureCounter($key, SignatureCounter::fromAuthenticatorData($authDataString));
            $userWebAuthn = (string) json_encode($storedKeys);

            return true;
        }

        if ($verificationResult === 0) {
            return false;
        }

        $opensslError = openssl_error_string();
        throw new Exception(
            'Cannot decode key response because of ' . ($opensslError === false ? 'unknown error' : $opensslError),
        );
    }

    public function setAppId(string $appId): void
    {
        $this->appId = $appId;
    }

    public function getAppId(): string
    {
        return $this->appId;
    }

    /**
     * Deterministic per-login decoy credential ID (32 bytes) for logins without stored keys.
     */
    private function decoyCredentialId(string $login): string
    {
        return hash_hmac(algo: 'sha256', data: $login, key: $this->decoySecret(), binary: true);
    }

    /**
     * Random per-installation key for the decoy credential IDs, created on first use.
     *
     * security.salt must not be used here: installations set up before 4.2 carry
     * md5(main.referenceURL) as salt, which anyone can compute from the public URL, and with it
     * the decoy for any login. The salt cannot be rotated either, stored password hashes depend on it.
     *
     * @throws RandomException
     */
    private function decoySecret(): string
    {
        $secret = (string) $this->configuration->get(self::DECOY_SECRET_KEY);
        if ($secret !== '') {
            return $secret;
        }

        // A concurrent request may have stored its secret first; reading the stored value back
        // instead of using the generated one keeps the decoy identical across both requests.
        $generated = bin2hex(random_bytes(32));
        $this->configuration->add(self::DECOY_SECRET_KEY, $generated);
        $stored = (string) $this->configuration->get(self::DECOY_SECRET_KEY);

        return $stored !== '' ? $stored : $generated;
    }

    private function relyingPartyOrigin(): RelyingPartyOrigin
    {
        return new RelyingPartyOrigin($this->appId, $this->configuration->getDefaultUrl());
    }

    /**
     * Keys stored before the counter was tracked carry none and start from zero.
     *
     * @throws Exception
     */
    private function advanceSignatureCounter(stdClass $key, SignatureCounter $received): void
    {
        $storedCounter = is_int($key->counter ?? null) ? $key->counter : 0;

        if (!$received->follows($storedCounter)) {
            throw new Exception(sprintf(
                'Signature counter did not increase (stored %d, received %d): the passkey may have been cloned',
                $storedCounter,
                $received->value,
            ));
        }

        $key->counter = $received->value;
    }

    /**
     * Decodes the clientDataJSON the authenticator signed over. This is the only trustworthy
     * source for the challenge, origin and type, because the signature covers exactly these bytes.
     *
     * @throws Exception
     */
    private function decodeSignedClientData(string $clientDataJson): stdClass
    {
        /** @var mixed $clientData */
        $clientData = json_decode($clientDataJson);
        if (!$clientData instanceof stdClass) {
            throw new Exception('No client data in info');
        }

        return $clientData;
    }

    /**
     * Normalizes a JSON-decoded byte list to a binary string; non-arrays
     * yield an empty string so the callers' validation fails loudly.
     */
    private function byteString(mixed $bytes): string
    {
        return is_array($bytes) ? $this->arrayToString($bytes) : '';
    }

    /**
     * Renders a JSON-decoded credential ID byte list as a comparable string.
     */
    private function idList(mixed $id): string
    {
        if (!is_array($id)) {
            return '';
        }

        return implode(',', array_map(static fn(mixed $byte): string => is_scalar($byte) ? (string) $byte : '', $id));
    }

    /**
     * Convert an array of uint8's to a binary string
     *
     * @param array<array-key, mixed> $array
     */
    private function arrayToString(array $array): string
    {
        return implode('', array_map(chr(...), $array));
    }

    /**
     * Convert a binary string to an array of uint8's
     */
    private function stringToArray(string $string): array
    {
        return array_map(ord(...), str_split($string));
    }
}
