<?php
/**
 * Passkeys (WebAuthn) as a second step for password logins - see mfa.php.
 *
 * A thin wrapper around web-auth/webauthn-lib, which does the verification (challenge, origin, RP ID, user
 * presence, signature, counter). This file only builds the options, keeps them in the session until the browser
 * answers, and stores credentials as the library's JSON. Attestation isn't checked (the options ask for "none"),
 * as with most passkey sites: any authenticator the user chooses is accepted.
 */

use Symfony\Component\Serializer\Encoder\JsonEncode;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;

class WebAuthnError extends Exception {}

class webauthn
{
    /** Seconds the browser has to answer a challenge */
    const TIMEOUT = 120;
    const ALG_ES256 = -7;
    const ALG_RS256 = -257;

    public static function base64urlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /** The relying party ID: the host AnthroRMS is served from */
    public static function rpId(): string
    {
        global $CONFIG;
        return parse_url($CONFIG['ROOTURL'], PHP_URL_HOST);
    }

    public static function origin(): string
    {
        global $CONFIG;
        $url = parse_url($CONFIG['ROOTURL']);
        return $url['scheme'] . '://' . $url['host'] . (isset($url['port']) ? ':' . $url['port'] : '');
    }

    private static function serializer()
    {
        static $serializer = null;
        if ($serializer === null) {
            $serializer = (new WebauthnSerializerFactory(AttestationStatementSupportManager::create([NoneAttestationStatementSupport::create()])))->create();
        }
        return $serializer;
    }

    private static function toJson($object): string
    {
        return self::serializer()->serialize($object, 'json', [AbstractObjectNormalizer::SKIP_NULL_VALUES => true, JsonEncode::OPTIONS => JSON_THROW_ON_ERROR]);
    }

    private static function ceremonies(): CeremonyStepManagerFactory
    {
        global $CONFIG;
        $factory = new CeremonyStepManagerFactory();
        $factory->setAllowedOrigins([self::origin()]);
        // Browsers only make passkeys over plain HTTP for local development, as the e2e suite runs
        if ($CONFIG['DEV'] and parse_url($CONFIG['ROOTURL'], PHP_URL_SCHEME) === 'http') $factory->setSecuredRelyingPartyId([self::rpId()]);
        return $factory;
    }

    /** Keeps the options until the browser answers them, which it can only do once */
    private static function remember(string $purpose, $options): array
    {
        $json = self::toJson($options);
        $_SESSION['webauthn'][$purpose] = ["options" => $json, "created" => time()];
        return json_decode($json, true);
    }

    private static function recall(string $purpose, string $class)
    {
        $stored = $_SESSION['webauthn'][$purpose] ?? null;
        unset($_SESSION['webauthn'][$purpose]);
        if (!$stored or $stored['created'] + self::TIMEOUT < time()) throw new WebAuthnError("The request timed out - please try again");
        return self::serializer()->deserialize($stored['options'], $class, 'json');
    }

    /** The browser's credential, posted as the JSON of PublicKeyCredential.toJSON() */
    private static function credential($json, string $responseClass)
    {
        if (!is_string($json)) throw new WebAuthnError("No passkey was given");
        try {
            $credential = self::serializer()->deserialize($json, PublicKeyCredential::class, 'json');
        } catch (Throwable $e) {
            throw new WebAuthnError("Malformed passkey response");
        }
        if (!$credential->response instanceof $responseClass) throw new WebAuthnError("Wrong type of response");
        return $credential;
    }

    /**
     * Options for navigator.credentials.create() to add a passkey for $user (a users row), as JSON-ready data.
     * @param string[] $existingCredentialIds base64url IDs of the user's passkeys, which mustn't be added again
     */
    public static function creationOptions(array $user, string $siteName, array $existingCredentialIds): array
    {
        $options = PublicKeyCredentialCreationOptions::create(
            PublicKeyCredentialRpEntity::create($siteName, self::rpId()),
            PublicKeyCredentialUserEntity::create($user['users_email'] ?: $user['users_username'], (string) $user['users_userid'], trim($user['users_name1'] . " " . $user['users_name2'])),
            random_bytes(32),
            [PublicKeyCredentialParameters::createPk(self::ALG_ES256), PublicKeyCredentialParameters::createPk(self::ALG_RS256)],
            AuthenticatorSelectionCriteria::create(null, AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_PREFERRED, AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_PREFERRED),
            PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            array_map(fn($id) => PublicKeyCredentialDescriptor::create(PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY, self::base64urlDecode($id)), $existingCredentialIds),
            self::TIMEOUT * 1000,
        );
        return self::remember("register", $options);
    }

    /**
     * Checks the browser's answer to creationOptions(). Returns the new passkey:
     * ["credentialId" => base64url, "record" => the library's credential record as JSON]
     */
    public static function verifyRegistration($credentialJson): array
    {
        $options = self::recall("register", PublicKeyCredentialCreationOptions::class);
        $credential = self::credential($credentialJson, AuthenticatorAttestationResponse::class);
        try {
            $record = AuthenticatorAttestationResponseValidator::create(self::ceremonies()->creationCeremony())->check($credential->response, $options, self::rpId());
        } catch (Throwable $e) {
            throw new WebAuthnError($e->getMessage());
        }
        return ["credentialId" => self::base64urlEncode($record->publicKeyCredentialId), "record" => self::toJson($record)];
    }

    /**
     * Options for navigator.credentials.get(), limited to the given passkeys, kept in the session under $purpose
     * @param string[] $credentialIds base64url
     */
    public static function requestOptions(string $purpose, array $credentialIds): array
    {
        $options = PublicKeyCredentialRequestOptions::create(
            random_bytes(32),
            self::rpId(),
            array_map(fn($id) => PublicKeyCredentialDescriptor::create(PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY, self::base64urlDecode($id)), $credentialIds),
            PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_PREFERRED,
            self::TIMEOUT * 1000,
        );
        return self::remember($purpose, $options);
    }

    /** The base64url ID of the passkey the browser answered with, to look up its record */
    public static function assertionCredentialId($credentialJson): string
    {
        return self::base64urlEncode(self::credential($credentialJson, AuthenticatorAssertionResponse::class)->rawId);
    }

    /**
     * Checks the browser's answer to requestOptions($purpose), signed by the passkey stored as $recordJson for user
     * $userid. Returns the updated record (its signature counter moves on).
     */
    public static function verifyAssertion(string $purpose, string $recordJson, $userid, $credentialJson): string
    {
        $options = self::recall($purpose, PublicKeyCredentialRequestOptions::class);
        $credential = self::credential($credentialJson, AuthenticatorAssertionResponse::class);
        try {
            $record = self::serializer()->deserialize($recordJson, CredentialRecord::class, 'json');
            $record = AuthenticatorAssertionResponseValidator::create(self::ceremonies()->requestCeremony())->check($record, $credential->response, $options, self::rpId(), (string) $userid);
        } catch (Throwable $e) {
            throw new WebAuthnError($e->getMessage());
        }
        return self::toJson($record);
    }

    private static function base64urlDecode(string $data): string
    {
        $decoded = base64_decode(strtr($data, '-_', '+/'), true);
        if ($decoded === false) throw new WebAuthnError("Malformed data");
        return $decoded;
    }
}
