<?php
require_once __DIR__ . '/../apiHeadSecure.php';

if (isset($_POST['theme'])) {
    // A theme from the account page's picker (or the top bar's light/dark switch). users_dark_mode, which the
    // mobile app reads, follows the theme's scheme; a "Match my device" choice leaves it as it was.
    $theme = $_POST['theme'];
    if (!is_string($theme) || !array_key_exists($theme, themeChoices())) finish(false, ["code" => "PARAM-ERROR", "message" => "There's no theme with that name"]);
    $update = ["users_theme" => $theme];
    if (isset(THEMES[$theme])) $update["users_dark_mode"] = THEMES[$theme]["scheme"] === "dark" ? 1 : 0;
} else {
    // Light or dark, as the mobile app asks: dark=1 for dark, nothing for light. A colour theme chosen on the
    // account page moves to that colour's light or dark version, so the web app shows the same; with no colour
    // chosen (or the plain "Match my device") the choice is cleared, as before themes.
    $dark = isset($_POST['dark']);
    $update = ["users_dark_mode" => $dark ? 1 : 0, "users_theme" => themeForDarkSwitch($AUTH->data['users_theme'] ?? null, $dark)];
}

$DBLIB->where("users_userid", $AUTH->data['users_userid']);
if ($DBLIB->update ('users', $update)) finish(true);
else finish(false);


/** @OA\Post(
 *     path="/account/theme.php", 
 *     summary="Theme", 
 *     description="Set the theme for the current user. Without `theme`, sets light (no `dark`) or dark (`dark` given): a colour theme chosen on the account page moves to that colour's light or dark version (Light, Dark and Black to Light or Dark, Black staying Black with `dark`), and otherwise any choice is cleared.",
 *     operationId="setTheme", 
 *     tags={"account"}, 
 *     @OA\Response(
 *         response="200", 
 *         description="OK",
 *         @OA\MediaType(
 *             mediaType="application/json", 
 *             @OA\Schema(ref="#/components/schemas/SimpleResponse"),
 *         ),
 *     ), 
 *     @OA\Parameter(
 *         name="dark",
 *         in="query",
 *         description="undefined",
 *         required="true", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 *     @OA\Parameter(
 *         name="theme",
 *         in="query",
 *         description="A theme: device (Light or Dark, as the device is set), light, dark, black, or a colour's version or its match-my-device choice: ash-device, ash-light, ash, midnight-device, midnight-light, midnight, forest-device, forest-light, forest, dusk-device, dusk-light, dusk, crimson-device, crimson-light, crimson, sepia-device, sepia, sepia-dark, mint-device, mint, mint-dark, rose-device, rose or rose-dark. Used instead of dark when given.",
 *         required="false", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 * )
 */