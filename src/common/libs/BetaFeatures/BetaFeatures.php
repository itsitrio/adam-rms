<?php
/**
 * Who has each beta feature. Pages, templates and endpoints ask here, never the tables themselves:
 *
 *   offeredTo()      Whether someone may use it: the server allows it for the business, and the business offers it to them
 *   enabledFor()     Whether they are using it, in place of what it replaces
 *   canSwitchBack()  Whether they can go back. Always, until the old way is retired ("only")
 *   invites()        Whether to ask them to try it
 *
 * The betas are listed in betas.php. Three things decide who has one: what the server's administrator has set
 * (betaFeatures), what the business has (betaFeaturesInstances) and the person's own choice in it (betaFeaturesUsers).
 *
 * $id is the beta's. $person is their users_userid, and instancePositions_id for their role; without it and $instanceId,
 * methods are about the current user in the business they are using.
 */
class BetaFeatures
{
    //What the server's administrator can set
    const HIDDEN = "hidden";
    const ALL = "all";
    const CHOSEN = "chosen";
    //What a business can
    const OFF = "off";
    const OFFER = "offer";
    const ON = "on";
    /**
     * Either can retire what the beta replaces: everyone has it, and nobody can switch back. The settings only take it for a
     * beta with onlyAllowed, but it is honored wherever it is already set.
     */
    const ONLY = "only";

    const SERVER_MODES = [self::HIDDEN, self::ALL, self::CHOSEN, self::ONLY];
    const BUSINESS_MODES = [self::OFF, self::OFFER, self::ON, self::ONLY];
    const OFFER_TO = ["everyone", "roles", "people"];

    private static ?array $server = null; //The rows of betaFeatures, by beta
    private static array $businesses = []; //Of betaFeaturesInstances, by business then beta
    private static array $people = []; //Of betaFeaturesUsers, by business, user then beta

    /** Every beta there is, by id: see betas.php */
    public static function all(): array
    {
        static $all = null;
        return $all ??= require __DIR__ . '/betas.php';
    }

    /** For an id from a request, which could be anything */
    public static function exists(mixed $id): bool
    {
        return is_string($id) and isset(self::all()[$id]);
    }

    /** What the server's administrator may set for a beta */
    public static function serverOptions(string $id): array
    {
        return self::options($id, self::SERVER_MODES);
    }

    /** What a business may set for a beta */
    public static function businessOptions(string $id): array
    {
        return self::options($id, self::BUSINESS_MODES);
    }

    private static function options(string $id, array $modes): array
    {
        return self::all()[$id]['onlyAllowed'] ? $modes : array_values(array_diff($modes, [self::ONLY]));
    }

    /** HIDDEN, ALL, CHOSEN or ONLY */
    public static function serverMode(string $id): string
    {
        $mode = self::exists($id) ? (self::serverRow($id)['betaFeatures_mode'] ?? null) : null;
        return in_array($mode, self::SERVER_MODES, true) ? $mode : self::HIDDEN;
    }

    /** Whether the server lets a business have it at all */
    public static function availableToInstance(string $id, ?int $instanceId = null): bool
    {
        $instanceId ??= self::currentInstanceId();
        if ($instanceId === null) return false;
        $server = self::serverMode($id);
        if ($server === self::CHOSEN) return (self::businessRow($id, $instanceId)['betaFeaturesInstances_allowed'] ?? 0) == 1;
        return $server !== self::HIDDEN;
    }

    /** What applies in a business, with the server's setting taken into account: OFF, OFFER, ON or ONLY */
    public static function businessMode(string $id, ?int $instanceId = null): string
    {
        $instanceId ??= self::currentInstanceId();
        if (!self::availableToInstance($id, $instanceId)) return self::OFF;
        if (self::serverMode($id) === self::ONLY) return self::ONLY;
        $mode = self::businessRow($id, $instanceId)['betaFeaturesInstances_mode'] ?? null;
        return in_array($mode, self::BUSINESS_MODES, true) ? $mode : self::OFF;
    }

    /** Who a business offers it to: ["to" => everyone, roles or people, "ids" => the instancePositions_ids or users_userids] */
    public static function offer(string $id, ?int $instanceId = null): array
    {
        $offer = json_decode((string) (self::businessRow($id, $instanceId ?? self::currentInstanceId())['betaFeaturesInstances_offer'] ?? ""), true);
        if (!is_array($offer) or !in_array($offer['to'] ?? null, self::OFFER_TO, true)) return ["to" => "everyone", "ids" => []];
        return ["to" => $offer['to'], "ids" => array_map("intval", (array) ($offer['ids'] ?? []))];
    }

    public static function offeredTo(string $id, ?array $person = null, ?int $instanceId = null): bool
    {
        $instanceId ??= self::currentInstanceId();
        $mode = self::businessMode($id, $instanceId);
        if ($mode !== self::OFFER) return $mode !== self::OFF;
        $person ??= self::currentPerson();
        $offer = self::offer($id, $instanceId);
        if ($offer['to'] === "everyone") return true;
        return in_array((int) ($offer['to'] === "roles" ? $person['instancePositions_id'] : $person['users_userid']), $offer['ids'], true);
    }

    public static function enabledFor(string $id, ?array $person = null, ?int $instanceId = null): bool
    {
        if (!self::offeredTo($id, $person, $instanceId)) return false;
        $mode = self::businessMode($id, $instanceId);
        if ($mode === self::ONLY or !self::all()[$id]['optIn']) return true;
        return (self::personRow($id, $person, $instanceId)['betaFeaturesUsers_choice'] ?? ($mode === self::ON ? "in" : "out")) === "in";
    }

    public static function canSwitchBack(string $id, ?array $person = null, ?int $instanceId = null): bool
    {
        return self::enabledFor($id, $person, $instanceId) and self::all()[$id]['optIn'] and self::businessMode($id, $instanceId) !== self::ONLY;
    }

    public static function invites(string $id, ?array $person = null, ?int $instanceId = null): bool
    {
        if (self::businessMode($id, $instanceId) !== self::OFFER or !self::offeredTo($id, $person, $instanceId) or !self::all()[$id]['optIn']) return false;
        $row = self::personRow($id, $person, $instanceId);
        return !isset($row['betaFeaturesUsers_choice']) and !isset($row['betaFeaturesUsers_dismissed']);
    }

    /** What templates need to know about a beta for the current user, or null if they aren't offered it */
    public static function forTemplates(string $id): ?array
    {
        if (!self::offeredTo($id)) return null;
        return self::all()[$id] + [
            "id" => $id, "enabled" => self::enabledFor($id), "canSwitchBack" => self::canSwitchBack($id), "invites" => self::invites($id), "feedbackUrl" => self::feedbackUrl($id),
        ];
    }

    /** Where its "Send feedback" goes, or null */
    public static function feedbackUrl(string $id): ?string
    {
        return self::all()[$id]['feedback'] ? self::cleanFeedbackUrl((string) (self::serverRow($id)['betaFeatures_feedbackUrl'] ?? "")) : null;
    }

    /** A web or mailto: address, or null */
    public static function cleanFeedbackUrl(string $url): ?string
    {
        $url = strlen($url) > 255 ? false : filter_var(trim($url), FILTER_VALIDATE_URL);
        return ($url and in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ["http", "https", "mailto"], true)) ? $url : null;
    }

    /** Saves the current user's own choice in the business they are using: "in" or "out" */
    public static function choose(string $id, string $choice): bool
    {
        return in_array($choice, ["in", "out"], true) and self::savePerson($id, ["betaFeaturesUsers_choice" => $choice]);
    }

    /** The current user said "Not now" to the invitation */
    public static function dismiss(string $id): bool
    {
        return self::savePerson($id, ["betaFeaturesUsers_dismissed" => date("Y-m-d H:i:s")]);
    }

    /** The current user is using it. Not when it is an administrator viewing the site as them */
    public static function used(string $id): void
    {
        global $AUTH;
        if (!$AUTH->data['viewSiteAs']) self::savePerson($id, ["betaFeaturesUsers_lastUsed" => date("Y-m-d H:i:s")]);
    }

    /** Saves what the business the current user is using has set: a mode, and who it is offered to (null keeps that as it is) */
    public static function saveBusiness(string $id, string $mode, ?array $offer = null): bool
    {
        return self::saveBusinessRow($id, self::currentInstanceId(), ["betaFeaturesInstances_mode" => $mode] + ($offer === null ? [] : ["betaFeaturesInstances_offer" => json_encode($offer)]));
    }

    /** Saves what the server's administrator has set. $businesses are the ids of those chosen to have it, or null to keep them */
    public static function saveServer(string $id, string $mode, ?string $feedbackUrl, ?array $businesses): bool
    {
        global $DBLIB;
        $DBLIB->startTransaction();
        $saved = self::save("betaFeatures", ["betaFeatures_beta" => $id], ["betaFeatures_mode" => $mode, "betaFeatures_feedbackUrl" => $feedbackUrl]);
        if ($businesses !== null) {
            $DBLIB->where("betaFeaturesInstances_beta", $id);
            $saved = ($DBLIB->update("betaFeaturesInstances", ["betaFeaturesInstances_allowed" => 0]) and $saved);
            foreach ($businesses as $instanceId) $saved = (self::saveBusinessRow($id, $instanceId, ["betaFeaturesInstances_allowed" => 1]) and $saved);
        }
        if ($saved) $DBLIB->commit();
        else $DBLIB->rollback();
        self::$server = null;
        self::$businesses = [];
        return $saved;
    }

    /** What the server admin's page shows: every beta, with what is set for it */
    public static function serverSettings(): array
    {
        global $DBLIB;
        $settings = [];
        foreach (self::all() as $id => $beta) {
            $DBLIB->where("betaFeaturesInstances_beta", $id);
            $DBLIB->where("betaFeaturesInstances_allowed", 1);
            $businesses = $DBLIB->getValue("betaFeaturesInstances", "instances_id", null) ?: [];
            $settings[$id] = $beta + [
                "id" => $id, "mode" => self::serverMode($id), "options" => self::serverOptions($id), "feedbackUrl" => self::serverRow($id)['betaFeatures_feedbackUrl'] ?? "", "businesses" => $businesses,
            ];
        }
        return $settings;
    }

    /** What the Beta features card of the business settings shows: each beta the server lets the business have, and who uses it */
    public static function businessSettings(): array
    {
        global $DBLIB;
        $instanceId = self::currentInstanceId();
        $settings = array_filter(self::all(), fn($id) => self::availableToInstance($id, $instanceId), ARRAY_FILTER_USE_KEY);
        if (!$settings) return [];
        $people = self::members($instanceId);
        //Everyone's choices at once, so that they aren't looked up one by one
        self::$people[$instanceId] = array_fill_keys(array_column($people, "users_userid"), []);
        $DBLIB->where("instances_id", $instanceId);
        foreach ($DBLIB->get("betaFeaturesUsers") ?: [] as $row) self::$people[$instanceId][$row['users_userid']][$row['betaFeaturesUsers_beta']] = $row;
        foreach ($settings as $id => &$beta) {
            $beta += ["id" => $id, "mode" => self::businessMode($id, $instanceId), "options" => self::businessOptions($id), "offer" => self::offer($id, $instanceId), "people" => []];
            foreach ($people as $person) {
                $row = self::personRow($id, $person, $instanceId);
                if (self::enabledFor($id, $person, $instanceId)) $state = "using";
                elseif (!self::offeredTo($id, $person, $instanceId)) $state = "notOffered";
                else $state = ($row['betaFeaturesUsers_choice'] ?? null) === "out" ? "switchedBack" : "offered";
                $beta['people'][] = $person + ["state" => $state, "lastUsed" => $row['betaFeaturesUsers_lastUsed'] ?? null];
            }
        }
        return $settings;
    }

    /** The people in a business */
    public static function members(int $instanceId): array
    {
        global $DBLIB;
        $DBLIB->join("instancePositions", "userInstances.instancePositions_id=instancePositions.instancePositions_id", "INNER");
        $DBLIB->join("users", "userInstances.users_userid=users.users_userid", "INNER");
        $DBLIB->where("instancePositions.instances_id", $instanceId);
        $DBLIB->where("userInstances_deleted", 0);
        $DBLIB->where("(userInstances_archived IS NULL OR userInstances_archived >= '" . date("Y-m-d H:i:s") . "')");
        $DBLIB->where("users_deleted", 0);
        $DBLIB->orderBy("users_name1", "ASC");
        $DBLIB->orderBy("users_name2", "ASC");
        $people = $DBLIB->get("userInstances", null, ["users.users_userid", "users_name1", "users_name2", "instancePositions.instancePositions_id", "instancePositions_displayName"]) ?: [];
        return array_values(array_column($people, null, "users_userid"));
    }

    /** The roles in a business */
    public static function roles(int $instanceId): array
    {
        global $DBLIB;
        $DBLIB->where("instances_id", $instanceId);
        $DBLIB->where("instancePositions_deleted", 0);
        $DBLIB->orderBy("instancePositions_rank", "ASC");
        $DBLIB->orderBy("instancePositions_displayName", "ASC");
        return $DBLIB->get("instancePositions", null, ["instancePositions_id", "instancePositions_displayName"]) ?: [];
    }

    private static function currentInstanceId(): ?int
    {
        global $AUTH;
        return (isset($AUTH) and $AUTH->login and $AUTH->data['instance']) ? (int) $AUTH->data['instance']['instances_id'] : null;
    }

    /** The current user, with their role in the business they are using: a server administrator visiting it has none */
    private static function currentPerson(): array
    {
        global $AUTH;
        return ["users_userid" => $AUTH->data['users_userid'], "instancePositions_id" => $AUTH->data['instance']['instancePositions_id'] ?? 0];
    }

    //Each of these is looked up once a request, and only once what comes before it allows the beta: with every beta hidden, that is one query

    private static function serverRow(string $id): array
    {
        global $DBLIB;
        self::$server ??= array_column($DBLIB->get("betaFeatures") ?: [], null, "betaFeatures_beta");
        return self::$server[$id] ?? [];
    }

    private static function businessRow(string $id, int $instanceId): array
    {
        global $DBLIB;
        if (!isset(self::$businesses[$instanceId])) {
            $DBLIB->where("instances_id", $instanceId);
            self::$businesses[$instanceId] = array_column($DBLIB->get("betaFeaturesInstances") ?: [], null, "betaFeaturesInstances_beta");
        }
        return self::$businesses[$instanceId][$id] ?? [];
    }

    private static function personRow(string $id, ?array $person, ?int $instanceId): array
    {
        global $DBLIB;
        $instanceId ??= self::currentInstanceId();
        $userId = ($person ?? self::currentPerson())['users_userid'];
        if (!isset(self::$people[$instanceId][$userId])) {
            $DBLIB->where("instances_id", $instanceId);
            $DBLIB->where("users_userid", $userId);
            self::$people[$instanceId][$userId] = array_column($DBLIB->get("betaFeaturesUsers") ?: [], null, "betaFeaturesUsers_beta");
        }
        return self::$people[$instanceId][$userId][$id] ?? [];
    }

    /** Only ever the current user's own row */
    private static function savePerson(string $id, array $values): bool
    {
        $instanceId = self::currentInstanceId();
        self::$people = [];
        return $instanceId !== null and self::save("betaFeaturesUsers", ["instances_id" => $instanceId, "users_userid" => self::currentPerson()['users_userid'], "betaFeaturesUsers_beta" => $id], $values);
    }

    private static function saveBusinessRow(string $id, ?int $instanceId, array $values): bool
    {
        self::$businesses = [];
        return $instanceId !== null and self::save("betaFeaturesInstances", ["instances_id" => $instanceId, "betaFeaturesInstances_beta" => $id], $values);
    }

    /** Adds the row with this key, or changes it. In one statement, as two pages opened at once would both find there isn't one */
    private static function save(string $table, array $key, array $values): bool
    {
        global $DBLIB;
        $DBLIB->onDuplicate($values);
        return (bool) $DBLIB->insert($table, $key + $values);
    }
}
