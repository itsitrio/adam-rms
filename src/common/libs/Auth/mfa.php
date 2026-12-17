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
    /** The longest a device is remembered for. Each business accepts remembered devices for this, 7 days, or not at all. */
    const REMEMBER_DAYS = 30;
    const REMEMBER_DAY_OPTIONS = [30, 7, 0];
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

    /** Which methods the code page (login/mfa.twig) offers the user */
    public static function methods($userid): array
    {
        return ["totp" => (bool) self::getTotp($userid), "passkey" => count(self::getPasskeys($userid)) > 0];
    }

    /** What the settings page shows: assets/templates/mfaSettings.twig. Passkey names only for the user themselves. */
    public static function settings($userid, bool $ownAccount): array
    {
        return [
            "enabled" => self::enabled($userid),
            "recoveryCodesLeft" => self::recoveryCodesLeft($userid),
            "totp" => (bool) self::getTotp($userid),
            "passkeys" => $ownAccount ? array_map(fn($passkey) => array_intersect_key($passkey, array_flip(["usersPasskeys_id", "usersPasskeys_name", "usersPasskeys_created", "usersPasskeys_lastUsed"])), self::getPasskeys($userid)) : [],
            "devices" => $ownAccount ? self::rememberedDevices($userid) : [],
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

    /** Turns off every method and removes the recovery codes and remembered devices */
    public static function disable($userid): void
    {
        global $DBLIB;
        self::removeTotp($userid);
        $DBLIB->where("users_userid", $userid);
        $DBLIB->where("usersPasskeys_deleted", 0);
        $DBLIB->update("usersPasskeys", ["usersPasskeys_deleted" => 1]);
        self::methodRemoved($userid);
    }

    /** Removes the authenticator app, and the recovery codes too if no other method is left */
    public static function removeTotp($userid): void
    {
        global $DBLIB;
        $DBLIB->where("users_userid", $userid);
        $DBLIB->where("usersMfaTotp_deleted", 0);
        $DBLIB->update("usersMfaTotp", ["usersMfaTotp_deleted" => 1]);
        self::methodRemoved($userid);
    }

    /** Once the last method has gone, the recovery codes and remembered devices go too */
    public static function methodRemoved($userid): void
    {
        if (self::enabled($userid)) return;
        self::deleteRecoveryCodes($userid);
        self::forgetDevices($userid);
    }

    /** The cookie a device remembered for this user keeps its token in. One per user, so people sharing a computer each have their own. */
    private static function deviceCookieName($userid): string
    {
        global $CONFIG;
        return 'mfaDevice_' . substr(hash_hmac('sha256', (string) $userid, $CONFIG['AUTH_JWTKey']), 0, 16);
    }

    /** Remembers this browser for the user, so password logins on it skip the code for REMEMBER_DAYS */
    public static function rememberDevice($userid): void
    {
        global $DBLIB, $CONFIG;
        $token = bin2hex(random_bytes(32));
        $expires = time() + self::REMEMBER_DAYS * 86400;
        $DBLIB->insert("usersMfaDevices", [
            "users_userid" => $userid,
            "usersMfaDevices_tokenHash" => hash('sha256', $token),
            "usersMfaDevices_name" => mb_substr(trim($_SERVER['HTTP_USER_AGENT'] ?? '') ?: "Unknown browser", 0, 255),
            "usersMfaDevices_created" => date('Y-m-d H:i:s'),
            "usersMfaDevices_expires" => date('Y-m-d H:i:s', $expires),
        ]);
        setcookie(self::deviceCookieName($userid), $token, [
            "expires" => $expires,
            "path" => parse_url($CONFIG['ROOTURL'], PHP_URL_PATH) ?: "/",
            "secure" => parse_url($CONFIG['ROOTURL'], PHP_URL_SCHEME) === "https",
            "httponly" => true,
            "samesite" => "Lax",
        ]);
    }

    /** The device row this browser's cookie remembers for the user, if it's still valid */
    public static function rememberedDevice($userid)
    {
        global $DBLIB;
        $token = $_COOKIE[self::deviceCookieName($userid)] ?? null;
        if (!is_string($token) or strlen($token) != 64) return false;
        $DBLIB->where("users_userid", $userid);
        $DBLIB->where("usersMfaDevices_tokenHash", hash('sha256', $token));
        $DBLIB->where("usersMfaDevices_deleted", 0);
        $DBLIB->where("usersMfaDevices_expires > ?", [date('Y-m-d H:i:s')]);
        return $DBLIB->getOne("usersMfaDevices");
    }

    /** The user's remembered devices, for their account page */
    public static function rememberedDevices($userid): array
    {
        global $DBLIB;
        $current = self::rememberedDevice($userid);
        $DBLIB->where("users_userid", $userid);
        $DBLIB->where("usersMfaDevices_deleted", 0);
        $DBLIB->where("usersMfaDevices_expires > ?", [date('Y-m-d H:i:s')]);
        $DBLIB->orderBy("usersMfaDevices_created", "DESC");
        $devices = $DBLIB->get("usersMfaDevices", null, ["usersMfaDevices_id", "usersMfaDevices_name", "usersMfaDevices_created", "usersMfaDevices_expires", "usersMfaDevices_lastUsed"]);
        foreach ($devices as &$device) $device['current'] = $current && $current['usersMfaDevices_id'] == $device['usersMfaDevices_id'];
        return $devices;
    }

    /** Forgets one of the user's remembered devices, or all of them. Sessions started with a forgotten device are asked for a code. */
    public static function forgetDevices($userid, $deviceId = null): int
    {
        global $DBLIB;
        $DBLIB->where("users_userid", $userid);
        $DBLIB->where("usersMfaDevices_deleted", 0);
        if ($deviceId !== null) $DBLIB->where("usersMfaDevices_id", $deviceId);
        $DBLIB->update("usersMfaDevices", ["usersMfaDevices_deleted" => 1]);
        return (int) $DBLIB->count;
    }

    /**
     * Starts the web session once the second step is done. $device is the remembered device that stood in for a
     * code, if one did: the session then only works in businesses that accept it (see bID::mfaStepUpRequired()).
     */
    public static function completeLogin($userid, $device = false): void
    {
        global $AUTH, $DBLIB;
        $pending = self::pendingChallenge();
        $keepInstance = $pending && !empty($pending['stepUp']) ? ["instanceID" => $_SESSION['instanceID'] ?? null, "instanceChosen" => $_SESSION['instanceChosen'] ?? null] : null;
        self::endChallenge();
        // A step-up replaces the session's token, so the old one can't be used without the code
        if (isset($_SESSION['token'])) {
            $DBLIB->where("authTokens_token", $_SESSION['token']);
            $DBLIB->update("authTokens", ["authTokens_valid" => 0]);
        }
        if ($device) {
            $_SESSION['mfaRememberedDevice'] = $device['usersMfaDevices_id'];
            $DBLIB->where("usersMfaDevices_id", $device['usersMfaDevices_id']);
            $DBLIB->update("usersMfaDevices", ["usersMfaDevices_lastUsed" => date('Y-m-d H:i:s')]);
        } else unset($_SESSION['mfaRememberedDevice']);
        $AUTH->generateToken($userid, false, "Web", "web-session");
        //A new token starts in the business the user's setting chooses, but a step-up stays where it was asked for
        if ($keepInstance) foreach ($keepInstance as $key => $value) if ($value !== null) $_SESSION[$key] = $value;
    }

    /**
     * Whether a session that skipped the code with a remembered device may be used in $instance (an instances row):
     * the business must accept remembered devices for at least as long ago as this one was remembered, and the
     * device must still be remembered. Sessions that entered a code (or didn't need one) always may.
     */
    public static function sessionAcceptedBy($instance): bool
    {
        global $DBLIB;
        if (!isset($_SESSION['mfaRememberedDevice'])) return true;
        $DBLIB->where("usersMfaDevices_id", $_SESSION['mfaRememberedDevice']);
        $DBLIB->where("usersMfaDevices_deleted", 0);
        $DBLIB->where("usersMfaDevices_expires > ?", [date('Y-m-d H:i:s')]);
        $device = $DBLIB->getOne("usersMfaDevices", ["usersMfaDevices_created"]);
        if (!$device) return false;
        if (!$instance) return true;
        $days = (int) ($instance['instances_mfaRememberDays'] ?? self::REMEMBER_DAYS);
        return $days > 0 and strtotime($device['usersMfaDevices_created']) + $days * 86400 > time();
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
    public static function startChallenge($userid, string $input, bool $stepUp = false): void
    {
        //A step-up is for a business the user has already moved into, which they stay in once they've given the code
        $_SESSION['mfaPending'] = ["users_userid" => $userid, "input" => $input, "started" => time(), "stepUp" => $stepUp];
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
