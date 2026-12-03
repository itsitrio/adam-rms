<?php
use OTPHP\TOTP;

/**
 * Multi-factor authentication for password logins.
 *
 * - Authenticator app codes (TOTP, RFC 6238: HMAC-SHA1, 6 digits, 30 second steps, from spomky-labs/otphp),
 *   which every mainstream authenticator app supports. A code is accepted one step either side of now to allow
 *   for clock drift, and never for a step at or before the last one accepted, so it can't be replayed.
 * - Passkeys (WebAuthn) - see webauthn.php.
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
    /** No 0/1/l/o, so a code read off paper can't be mistyped */
    private const RECOVERY_ALPHABET = 'abcdefghijkmnpqrstuvwxyz23456789';

    public static function generateSecret(): string
    {
        return TOTP::generate(null, 20)->getSecret();
    }

    /** The step a code matches, or false. Steps at or before $lastStep have been used already. */
    public static function matchTotp(string $secret, string $code, ?int $lastStep = null)
    {
        $code = preg_replace('/\s+/', '', $code);
        if (!preg_match('/^\d{' . self::TOTP_DIGITS . '}$/', $code)) return false;
        $totp = TOTP::createFromSecret($secret);
        $now = intdiv(time(), self::TOTP_PERIOD);
        // Checked step by step, rather than with TOTP::verify(), so the step can be remembered and not accepted again
        for ($step = $now - self::TOTP_WINDOW; $step <= $now + self::TOTP_WINDOW; $step++) {
            if ($lastStep !== null and $step <= $lastStep) continue;
            if (hash_equals($totp->at($step * self::TOTP_PERIOD), $code)) return $step;
        }
        return false;
    }

    public static function provisioningUri(string $secret, string $accountName, string $issuer): string
    {
        $totp = TOTP::createFromSecret($secret);
        $totp->setLabel($accountName);
        $totp->setIssuer($issuer);
        return $totp->getProvisioningUri();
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

    /** The user's passkeys */
    public static function getPasskeys($userid): array
    {
        global $DBLIB;
        $DBLIB->where("users_userid", $userid);
        $DBLIB->where("usersPasskeys_deleted", 0);
        $DBLIB->orderBy("usersPasskeys_created", "ASC");
        return $DBLIB->get("usersPasskeys");
    }

    /** Whether a password login for this user needs a second step */
    public static function enabled($userid): bool
    {
        return self::getTotp($userid) or count(self::getPasskeys($userid)) > 0;
    }

    /** What the settings page shows: assets/templates/mfaSettings.twig. Passkey names only for the user themselves. */
    public static function settings($userid, bool $ownAccount): array
    {
        return [
            "enabled" => self::enabled($userid),
            "recoveryCodesLeft" => self::recoveryCodesLeft($userid),
            "totp" => (bool) self::getTotp($userid),
            "passkeys" => $ownAccount ? array_map(fn($passkey) => array_intersect_key($passkey, array_flip(["usersPasskeys_id", "usersPasskeys_name", "usersPasskeys_created", "usersPasskeys_lastUsed"])), self::getPasskeys($userid)) : [],
        ];
    }

    /** Called when a method is added: the first one comes with recovery codes, which are returned */
    public static function recoveryCodesForNewMethod($userid): array
    {
        if (self::recoveryCodesLeft($userid) > 0) return [];
        return self::generateRecoveryCodes($userid);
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
        self::removeTotp($userid);
        $DBLIB->where("users_userid", $userid);
        $DBLIB->where("usersPasskeys_deleted", 0);
        $DBLIB->update("usersPasskeys", ["usersPasskeys_deleted" => 1]);
        self::deleteRecoveryCodes($userid);
    }

    /** Removes the authenticator app, and the recovery codes too if no other method is left */
    public static function removeTotp($userid): void
    {
        global $DBLIB;
        $DBLIB->where("users_userid", $userid);
        $DBLIB->where("usersMfaTotp_deleted", 0);
        $DBLIB->update("usersMfaTotp", ["usersMfaTotp_deleted" => 1]);
        if (!self::enabled($userid)) self::deleteRecoveryCodes($userid);
    }

    /** Whether too many wrong passwords or codes have been tried for this login recently */
    public static function lockedOut(array $pending): bool
    {
        global $DBLIB;
        $DBLIB->where("loginAttempts_timestamp >= ?", [date('Y-m-d G:i:s', strtotime('-5 minutes'))]);
        $DBLIB->where("loginAttempts_successful", 0);
        $DBLIB->where("loginAttempts_textEntered", $pending['input']);
        return $DBLIB->getValue("loginAttempts", "count(*)") > 6;
    }

    /** Wrong codes count towards the same limit as wrong passwords, so the password step locks too */
    public static function recordFailure(array $pending): void
    {
        global $DBLIB;
        if (isset($_SERVER["HTTP_CF_CONNECTING_IP"])) $ipAddress = $_SERVER["HTTP_CF_CONNECTING_IP"];
        elseif (isset($_SERVER["HTTP_X_FORWARDED_FOR"])) $ipAddress = explode(",", $_SERVER["HTTP_X_FORWARDED_FOR"])[0];
        else $ipAddress = $_SERVER["REMOTE_ADDR"];
        $DBLIB->insert('loginAttempts', [
            "loginAttempts_ip" => $ipAddress,
            "loginAttempts_textEntered" => $pending['input'],
            "loginAttempts_timestamp" => date('Y-m-d G:i:s'),
            "loginAttempts_blocked" => '0',
            "loginAttempts_successful" => '0'
        ]);
    }

    /** Whether the user waiting to log in can still do so */
    public static function pendingUserActive(array $pending): bool
    {
        global $DBLIB;
        $DBLIB->where("users_userid", $pending['users_userid']);
        $DBLIB->where("users_deleted", 0);
        $DBLIB->where("users_suspended", 0);
        return (bool) $DBLIB->getValue("users", "users_userid");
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
