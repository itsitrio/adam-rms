<?php
/**
 * Passkeys (WebAuthn) as a second step for password logins - see mfa.php.
 *
 * Verifies what the browser's navigator.credentials.create() and .get() return, following the WebAuthn Level 2
 * "registering a new credential" and "verifying an authentication assertion" steps. Attestation isn't checked
 * (the options ask for "none"), as with most passkey sites: any authenticator the user chooses is accepted.
 * Public keys are ES256 (P-256) or RS256, which between them cover every mainstream passkey provider.
 */
class WebAuthnError extends Exception {}

class webauthn
{
    const ALG_ES256 = -7;
    const ALG_RS256 = -257;
    /** Seconds the browser has to answer a challenge */
    const TIMEOUT = 120;
    private const FLAG_USER_PRESENT = 0x01;
    private const FLAG_ATTESTED_CREDENTIAL = 0x40;

    public static function base64urlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public static function base64urlDecode($data): string
    {
        if (!is_string($data)) throw new WebAuthnError("Missing data");
        $decoded = base64_decode(strtr($data, '-_', '+/'), true);
        if ($decoded === false) throw new WebAuthnError("Malformed data");
        return $decoded;
    }

    /** The relying party ID: the host AdamRMS is served from */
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

    /** A new challenge, kept in the session under $purpose until it's answered */
    public static function newChallenge(string $purpose): string
    {
        $challenge = random_bytes(32);
        $_SESSION['webauthn'][$purpose] = ["challenge" => $challenge, "created" => time()];
        return self::base64urlEncode($challenge);
    }

    /** The challenge for $purpose, which can only be answered once */
    private static function takeChallenge(string $purpose): string
    {
        $stored = $_SESSION['webauthn'][$purpose] ?? null;
        unset($_SESSION['webauthn'][$purpose]);
        if (!$stored or $stored['created'] + self::TIMEOUT < time()) throw new WebAuthnError("The request timed out - please try again");
        return $stored['challenge'];
    }

    private static function checkClientData(string $clientDataJSON, string $type, string $challenge): void
    {
        $clientData = json_decode($clientDataJSON, true);
        if (!is_array($clientData)) throw new WebAuthnError("Malformed client data");
        if (($clientData['type'] ?? null) !== $type) throw new WebAuthnError("Wrong type of response");
        if (!is_string($clientData['challenge'] ?? null) or !hash_equals(self::base64urlEncode($challenge), $clientData['challenge'])) throw new WebAuthnError("Wrong challenge");
        if (($clientData['origin'] ?? null) !== self::origin()) throw new WebAuthnError("Wrong origin");
    }

    /** The parts of authenticator data (WebAuthn 6.1), checked against this site */
    private static function parseAuthData(string $authData): array
    {
        if (strlen($authData) < 37) throw new WebAuthnError("Authenticator data too short");
        if (!hash_equals(hash('sha256', self::rpId(), true), substr($authData, 0, 32))) throw new WebAuthnError("Passkey is for another site");
        $flags = ord($authData[32]);
        if (!($flags & self::FLAG_USER_PRESENT)) throw new WebAuthnError("User wasn't present");
        $parsed = ["flags" => $flags, "signCount" => unpack('N', substr($authData, 33, 4))[1]];
        if ($flags & self::FLAG_ATTESTED_CREDENTIAL) {
            if (strlen($authData) < 55) throw new WebAuthnError("Authenticator data too short");
            $length = unpack('n', substr($authData, 53, 2))[1];
            $parsed['credentialId'] = substr($authData, 55, $length);
            if (strlen($parsed['credentialId']) != $length) throw new WebAuthnError("Authenticator data too short");
            $offset = 55 + $length;
            $parsed['publicKey'] = self::coseToPem(cbor::decode($authData, $offset));
        }
        return $parsed;
    }

    /** Converts a COSE public key (RFC 8152) to PEM for openssl_verify */
    private static function coseToPem($key): string
    {
        if (!is_array($key)) throw new WebAuthnError("Malformed public key");
        $alg = $key[3] ?? null;
        if ($alg === self::ALG_ES256) {
            if (($key[1] ?? null) !== 2 or ($key[-1] ?? null) !== 1 or !is_string($key[-2] ?? null) or !is_string($key[-3] ?? null) or strlen($key[-2]) != 32 or strlen($key[-3]) != 32) throw new WebAuthnError("Malformed P-256 key");
            // SubjectPublicKeyInfo for id-ecPublicKey on prime256v1, with the uncompressed point
            $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . "\x04" . $key[-2] . $key[-3];
        } elseif ($alg === self::ALG_RS256) {
            if (($key[1] ?? null) !== 3 or !is_string($key[-1] ?? null) or !is_string($key[-2] ?? null)) throw new WebAuthnError("Malformed RSA key");
            $rsaKey = self::derSequence(self::derInteger($key[-1]) . self::derInteger($key[-2]));
            $der = self::derSequence(self::derSequence(hex2bin('06092a864886f70d010101') . "\x05\x00") . "\x03" . self::derLength(strlen($rsaKey) + 1) . "\x00" . $rsaKey);
        } else throw new WebAuthnError("Unsupported passkey type");
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
        if (!openssl_pkey_get_public($pem)) throw new WebAuthnError("Malformed public key");
        return $pem;
    }

    private static function derLength(int $length): string
    {
        if ($length < 128) return chr($length);
        $bytes = ltrim(pack('N', $length), "\x00");
        return chr(0x80 | strlen($bytes)) . $bytes;
    }

    private static function derSequence(string $contents): string
    {
        return "\x30" . self::derLength(strlen($contents)) . $contents;
    }

    private static function derInteger(string $unsigned): string
    {
        $unsigned = ltrim($unsigned, "\x00");
        if ($unsigned === '' or ord($unsigned[0]) & 0x80) $unsigned = "\x00" . $unsigned;
        return "\x02" . self::derLength(strlen($unsigned)) . $unsigned;
    }

    /**
     * Checks the response to navigator.credentials.create() for a challenge from newChallenge("register").
     * Returns the new credential: ["credentialId" => base64url, "publicKey" => PEM, "signCount" => int]
     */
    public static function verifyRegistration($clientDataJSON, $attestationObject): array
    {
        $challenge = self::takeChallenge("register");
        self::checkClientData(self::base64urlDecode($clientDataJSON), "webauthn.create", $challenge);
        $offset = 0;
        $attestation = cbor::decode(self::base64urlDecode($attestationObject), $offset);
        if (!is_array($attestation) or !is_string($attestation['authData'] ?? null)) throw new WebAuthnError("Malformed attestation");
        $authData = self::parseAuthData($attestation['authData']);
        if (!isset($authData['credentialId'])) throw new WebAuthnError("No passkey in the response");
        return ["credentialId" => self::base64urlEncode($authData['credentialId']), "publicKey" => $authData['publicKey'], "signCount" => $authData['signCount']];
    }

    /**
     * Checks the response to navigator.credentials.get() for a challenge from newChallenge($purpose), signed by
     * the passkey with $publicKey. Returns the authenticator's new signature counter.
     */
    public static function verifyAssertion(string $purpose, string $publicKey, int $storedSignCount, $clientDataJSON, $authenticatorData, $signature): int
    {
        $challenge = self::takeChallenge($purpose);
        $clientDataRaw = self::base64urlDecode($clientDataJSON);
        $authDataRaw = self::base64urlDecode($authenticatorData);
        self::checkClientData($clientDataRaw, "webauthn.get", $challenge);
        $authData = self::parseAuthData($authDataRaw);
        if (openssl_verify($authDataRaw . hash('sha256', $clientDataRaw, true), self::base64urlDecode($signature), $publicKey, OPENSSL_ALGO_SHA256) !== 1) throw new WebAuthnError("Wrong signature");
        // A counter that doesn't go up means the passkey may have been copied. Synced passkeys always send 0.
        if (($authData['signCount'] > 0 or $storedSignCount > 0) and $authData['signCount'] <= $storedSignCount) throw new WebAuthnError("Passkey counter went backwards");
        return $authData['signCount'];
    }
}

/** Just enough CBOR (RFC 8949) to read WebAuthn's attestation objects and COSE keys: no floats or indefinite lengths */
class cbor
{
    const MAX_DEPTH = 16;

    public static function decode(string $data, int &$offset, int $depth = 0)
    {
        if ($depth > self::MAX_DEPTH) throw new WebAuthnError("CBOR nested too deeply");
        $initial = ord(self::read($data, $offset, 1));
        $major = $initial >> 5;
        $info = $initial & 0x1f;
        if ($major == 7) {
            if ($info == 20) return false;
            if ($info == 21) return true;
            if ($info == 22) return null;
            throw new WebAuthnError("Unsupported CBOR value");
        }
        if ($info < 24) $value = $info;
        elseif ($info == 24) $value = ord(self::read($data, $offset, 1));
        elseif ($info == 25) $value = unpack('n', self::read($data, $offset, 2))[1];
        elseif ($info == 26) $value = unpack('N', self::read($data, $offset, 4))[1];
        elseif ($info == 27) {
            $value = unpack('J', self::read($data, $offset, 8))[1];
            if ($value < 0) throw new WebAuthnError("CBOR value too large");
        } else throw new WebAuthnError("Unsupported CBOR length");

        switch ($major) {
            case 0:
                return $value;
            case 1:
                return -1 - $value;
            case 2:
            case 3:
                return self::read($data, $offset, $value);
            case 4:
                $array = [];
                for ($i = 0; $i < $value; $i++) $array[] = self::decode($data, $offset, $depth + 1);
                return $array;
            case 5:
                $map = [];
                for ($i = 0; $i < $value; $i++) {
                    $key = self::decode($data, $offset, $depth + 1);
                    if (!is_int($key) and !is_string($key)) throw new WebAuthnError("Unsupported CBOR map key");
                    $map[$key] = self::decode($data, $offset, $depth + 1);
                }
                return $map;
            default: // 6: tags aren't used by WebAuthn
                throw new WebAuthnError("Unsupported CBOR type");
        }
    }

    private static function read(string $data, int &$offset, int $length): string
    {
        if ($length < 0 or $offset + $length > strlen($data)) throw new WebAuthnError("CBOR data too short");
        $bytes = substr($data, $offset, $length);
        $offset += $length;
        return $bytes;
    }
}
