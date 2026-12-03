<?php
/**
 * Multi-factor authentication for password logins.
 *
 * - Authenticator app codes (TOTP, RFC 6238: HMAC-SHA1, 6 digits, 30 second steps), which every
 *   mainstream authenticator app supports. A code is accepted one step either side of now to allow
 *   for clock drift, and never for a step at or before the last one accepted, so it can't be replayed.
 * - Recovery codes: ten one-time codes, stored hashed, shown to the user once when generated.
 *
 * Google/Microsoft logins and mobile app tokens don't use this - see api/login/login.php.
 */
class mfa
{
    const TOTP_PERIOD = 30;
    const TOTP_DIGITS = 6;
    const TOTP_WINDOW = 1;
    const RECOVERY_CODE_COUNT = 10;
    /** Seconds a user has to enter their code after entering their password */
    const PENDING_LIFETIME = 300;
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    /** No 0/1/l/o, so a code read off paper can't be mistyped */
    private const RECOVERY_ALPHABET = 'abcdefghijkmnpqrstuvwxyz23456789';

    public static function generateSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    public static function base32Encode(string $data): string
    {
        $bits = '';
        foreach (str_split($data) as $char) $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        $output = '';
        foreach (str_split($bits, 5) as $chunk) $output .= self::BASE32_ALPHABET[bindec(str_pad($chunk, 5, '0'))];
        return $output;
    }

    public static function base32Decode(string $data): string
    {
        $data = strtoupper(preg_replace('/[\s=]/', '', $data));
        $bits = '';
        foreach (str_split($data) as $char) {
            $value = strpos(self::BASE32_ALPHABET, $char);
            if ($value === false) return '';
            $bits .= str_pad(decbin($value), 5, '0', STR_PAD_LEFT);
        }
        $output = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) == 8) $output .= chr(bindec($byte));
        }
        return $output;
    }

    /** The code for a 30-second step (RFC 4226 HOTP with the step as the counter) */
    public static function totpCode(string $secret, int $step): string
    {
        $hash = hash_hmac('sha1', pack('J', $step), self::base32Decode($secret), true);
        $offset = ord($hash[19]) & 0x0f;
        $value = ((ord($hash[$offset]) & 0x7f) << 24) | (ord($hash[$offset + 1]) << 16) | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);
        return str_pad((string) ($value % (10 ** self::TOTP_DIGITS)), self::TOTP_DIGITS, '0', STR_PAD_LEFT);
    }

    /** The step a code matches, or false. Steps at or before $lastStep have been used already. */
    public static function matchTotp(string $secret, string $code, ?int $lastStep = null)
    {
        $code = preg_replace('/\s+/', '', $code);
        if (!preg_match('/^\d{' . self::TOTP_DIGITS . '}$/', $code)) return false;
        $now = intdiv(time(), self::TOTP_PERIOD);
        for ($step = $now - self::TOTP_WINDOW; $step <= $now + self::TOTP_WINDOW; $step++) {
            if ($lastStep !== null and $step <= $lastStep) continue;
            if (hash_equals(self::totpCode($secret, $step), $code)) return $step;
        }
        return false;
    }

    public static function provisioningUri(string $secret, string $accountName, string $issuer): string
    {
        return 'otpauth://totp/' . rawurlencode($issuer) . ':' . rawurlencode($accountName)
            . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer)
            . '&algorithm=SHA1&digits=' . self::TOTP_DIGITS . '&period=' . self::TOTP_PERIOD;
    }

    /** Whether $password is the current password of $user (a row of the users table) */
    public static function checkPassword(array $user, $password): bool
    {
        if (!$user['users_password'] or !is_string($password)) return false;
        return hash_equals($user['users_password'], hash($user['users_hash'], $user['users_salty1'] . $password . $user['users_salty2']));
    }

    /** The user's confirmed authenticator app, if they have one */
    public static function getTotp($userid)
    {
        global $DBLIB;
        $DBLIB->where("users_userid", $userid);
        $DBLIB->where("usersMfaTotp_confirmed", 1);
        $DBLIB->where("usersMfaTotp_deleted", 0);
        $DBLIB->orderBy("usersMfaTotp_id", "DESC");
        return $DBLIB->getOne("usersMfaTotp");
    }

    /** Whether a password login for this user needs a second step */
    public static function enabled($userid): bool
    {
        return (bool) self::getTotp($userid);
    }

    public static function recoveryCodesLeft($userid): int
    {
        global $DBLIB;
        $DBLIB->where("users_userid", $userid);
        $DBLIB->where("usersMfaRecoveryCodes_deleted", 0);
        $DBLIB->where("usersMfaRecoveryCodes_used IS NULL");
        return (int) $DBLIB->getValue("usersMfaRecoveryCodes", "COUNT(*)");
    }

    /** Replaces the user's recovery codes with new ones, and returns them - this is the only time they're seen */
    public static function generateRecoveryCodes($userid): array
    {
        global $DBLIB;
        self::deleteRecoveryCodes($userid);
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODE_COUNT; $i++) {
            $code = '';
            for ($c = 0; $c < 10; $c++) $code .= self::RECOVERY_ALPHABET[random_int(0, strlen(self::RECOVERY_ALPHABET) - 1)];
            $code = substr($code, 0, 5) . '-' . substr($code, 5);
            $DBLIB->insert("usersMfaRecoveryCodes", [
                "users_userid" => $userid,
                "usersMfaRecoveryCodes_hash" => password_hash(self::normaliseRecoveryCode($code), PASSWORD_DEFAULT),
                "usersMfaRecoveryCodes_created" => date('Y-m-d H:i:s'),
            ]);
            $codes[] = $code;
        }
        return $codes;
    }

    public static function deleteRecoveryCodes($userid): void
    {
        global $DBLIB;
        $DBLIB->where("users_userid", $userid);
        $DBLIB->where("usersMfaRecoveryCodes_deleted", 0);
        $DBLIB->update("usersMfaRecoveryCodes", ["usersMfaRecoveryCodes_deleted" => 1]);
    }

    private static function normaliseRecoveryCode(string $code): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower($code));
    }

    /** Checks an authenticator app code, then a recovery code, and uses it up if it's right */
    public static function verifyCode($userid, string $code): bool
    {
        global $DBLIB;
        $totp = self::getTotp($userid);
        if ($totp) {
            $step = self::matchTotp($totp['usersMfaTotp_secret'], $code, $totp['usersMfaTotp_lastStep'] === null ? null : (int) $totp['usersMfaTotp_lastStep']);
            if ($step !== false) {
                // Only move forward, so two requests with the same code can't both succeed
                $DBLIB->where("usersMfaTotp_id", $totp['usersMfaTotp_id']);
                $DBLIB->where("(usersMfaTotp_lastStep IS NULL OR usersMfaTotp_lastStep < ?)", [$step]);
                $DBLIB->update("usersMfaTotp", ["usersMfaTotp_lastStep" => $step]);
                if ($DBLIB->count == 1) return true;
            }
        }

        $normalised = self::normaliseRecoveryCode($code);
        if (strlen($normalised) != 10) return false;
        $DBLIB->where("users_userid", $userid);
        $DBLIB->where("usersMfaRecoveryCodes_deleted", 0);
        $DBLIB->where("usersMfaRecoveryCodes_used IS NULL");
        $recoveryCodes = $DBLIB->get("usersMfaRecoveryCodes", null, ["usersMfaRecoveryCodes_id", "usersMfaRecoveryCodes_hash"]);
        foreach ($recoveryCodes as $recoveryCode) {
            if (password_verify($normalised, $recoveryCode['usersMfaRecoveryCodes_hash'])) {
                $DBLIB->where("usersMfaRecoveryCodes_id", $recoveryCode['usersMfaRecoveryCodes_id']);
                $DBLIB->where("usersMfaRecoveryCodes_used IS NULL");
                $DBLIB->update("usersMfaRecoveryCodes", ["usersMfaRecoveryCodes_used" => date('Y-m-d H:i:s')]);
                return $DBLIB->count == 1;
            }
        }
        return false;
    }

    /** Turns off every method and removes the recovery codes */
    public static function disable($userid): void
    {
        global $DBLIB;
        $DBLIB->where("users_userid", $userid);
        $DBLIB->where("usersMfaTotp_deleted", 0);
        $DBLIB->update("usersMfaTotp", ["usersMfaTotp_deleted" => 1]);
        self::deleteRecoveryCodes($userid);
    }

    /** Called once the password is right: the user is half logged in until they enter a code */
    public static function startChallenge($userid, string $input): void
    {
        $_SESSION['mfaPending'] = ["users_userid" => $userid, "input" => $input, "started" => time()];
    }

    /** The half-finished login waiting for a code, or false */
    public static function pendingChallenge()
    {
        if (!isset($_SESSION['mfaPending']) or !is_array($_SESSION['mfaPending'])) return false;
        if ($_SESSION['mfaPending']['started'] + self::PENDING_LIFETIME < time()) {
            unset($_SESSION['mfaPending']);
            return false;
        }
        return $_SESSION['mfaPending'];
    }

    public static function endChallenge(): void
    {
        unset($_SESSION['mfaPending']);
    }
}
