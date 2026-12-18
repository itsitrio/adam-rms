<?php
require_once __DIR__ . '/../apiHeadSecure.php';

if (isset($_POST['theme'])) {
    // A theme from the account page's picker (or the top bar's light/dark switch). users_dark_mode, which the
    // mobile app reads, follows the theme's scheme; "Match my device" leaves it as it was.
    $theme = $_POST['theme'];
    if (!is_string($theme) || !array_key_exists($theme, themeChoices())) finish(false, ["code" => "PARAM-ERROR", "message" => "There's no theme with that name"]);
    $update = ["users_theme" => $theme];
    if ($theme !== THEME_DEVICE) $update["users_dark_mode"] = THEMES[$theme]["scheme"] === "dark" ? 1 : 0;
} else {
    // Light or dark, as the mobile app asks: dark=1 for dark, nothing for light. It replaces any theme chosen on
    // the account page, so the web app shows the same.
    $update = ["users_dark_mode" => isset($_POST['dark']) ? 1 : 0, "users_theme" => null];
}

$DBLIB->where("users_userid", $AUTH->data['users_userid']);
if ($DBLIB->update ('users', $update)) finish(true);
else finish(false);


/** @OA\Post(
 *     path="/account/theme.php", 
 *     summary="Theme", 
 *     description="Set the theme for the current user. Without `theme`, sets light (no `dark`) or dark (`dark` given) and clears any theme chosen on the account page.",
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
 *         description="A theme: device (match the device's light or dark setting), light, ash, dark, black, midnight, forest, dusk, crimson, sepia, mint or rose. Used instead of dark when given.",
 *         required="false", 
 *         @OA\Schema(
 *             type="string"), 
 *         ), 
 * )
 */