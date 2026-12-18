<?php
/**
 * The themes a user can choose on their account page.
 *
 * Each key in THEMES is a block of colours in static-assets/css/themes.css ([data-theme="key"]); "scheme" says
 * whether the theme is light or dark, which decides AdminLTE's dark mode, the top bar and the logo, and what
 * users_dark_mode (which the mobile app reads) is set to. Every theme belongs to a colour (THEME_COLOURS), which
 * has a light and a dark version, and "next" is the theme the top bar's light/dark button moves to: the colour's
 * other version, or for Light, Dark and Black, the next of the three. To add a theme, add it here and add its
 * block to themes.css: a static test checks every theme here has a complete block with the same scheme, that its
 * colours are readable, and that the colours and "next" fit together.
 *
 * Keys are saved in users_theme, so a key must keep meaning the same colours once released.
 */
const THEME_COLOURS = [
    "standard" => "Light, Dark and Black",
    "ash" => "Ash",
    "midnight" => "Midnight Blue",
    "forest" => "Forest",
    "dusk" => "Dusk",
    "crimson" => "Crimson",
    "sepia" => "Sepia",
    "mint" => "Mint",
    "rose" => "Rose",
];
const THEMES = [
    "light" => ["name" => "Light", "label" => "Light", "scheme" => "light", "colour" => "standard", "next" => "dark"],
    "dark" => ["name" => "Dark", "label" => "Dark", "scheme" => "dark", "colour" => "standard", "next" => "black"],
    "black" => ["name" => "Black", "label" => "Black", "scheme" => "dark", "colour" => "standard", "next" => "light"],
    "ash-light" => ["name" => "Ash (light)", "label" => "Light", "scheme" => "light", "colour" => "ash", "next" => "ash"],
    "ash" => ["name" => "Ash (dark)", "label" => "Dark", "scheme" => "dark", "colour" => "ash", "next" => "ash-light"],
    "midnight-light" => ["name" => "Midnight Blue (light)", "label" => "Light", "scheme" => "light", "colour" => "midnight", "next" => "midnight"],
    "midnight" => ["name" => "Midnight Blue (dark)", "label" => "Dark", "scheme" => "dark", "colour" => "midnight", "next" => "midnight-light"],
    "forest-light" => ["name" => "Forest (light)", "label" => "Light", "scheme" => "light", "colour" => "forest", "next" => "forest"],
    "forest" => ["name" => "Forest (dark)", "label" => "Dark", "scheme" => "dark", "colour" => "forest", "next" => "forest-light"],
    "dusk-light" => ["name" => "Dusk (light)", "label" => "Light", "scheme" => "light", "colour" => "dusk", "next" => "dusk"],
    "dusk" => ["name" => "Dusk (dark)", "label" => "Dark", "scheme" => "dark", "colour" => "dusk", "next" => "dusk-light"],
    "crimson-light" => ["name" => "Crimson (light)", "label" => "Light", "scheme" => "light", "colour" => "crimson", "next" => "crimson"],
    "crimson" => ["name" => "Crimson (dark)", "label" => "Dark", "scheme" => "dark", "colour" => "crimson", "next" => "crimson-light"],
    "sepia" => ["name" => "Sepia (light)", "label" => "Light", "scheme" => "light", "colour" => "sepia", "next" => "sepia-dark"],
    "sepia-dark" => ["name" => "Sepia (dark)", "label" => "Dark", "scheme" => "dark", "colour" => "sepia", "next" => "sepia"],
    "mint" => ["name" => "Mint (light)", "label" => "Light", "scheme" => "light", "colour" => "mint", "next" => "mint-dark"],
    "mint-dark" => ["name" => "Mint (dark)", "label" => "Dark", "scheme" => "dark", "colour" => "mint", "next" => "mint"],
    "rose" => ["name" => "Rose (light)", "label" => "Light", "scheme" => "light", "colour" => "rose", "next" => "rose-dark"],
    "rose-dark" => ["name" => "Rose (dark)", "label" => "Dark", "scheme" => "dark", "colour" => "rose", "next" => "rose"],
];
/**
 * "Match my device" choices, one per colour: not a set of colours, but the colour's light or dark version, as the
 * device is set. THEME_DEVICE is the plain one (Light or Dark; Black isn't part of it).
 */
const THEME_DEVICE = "device";
const THEME_DEVICES = [
    THEME_DEVICE => ["name" => "Match my device", "colour" => "standard", "light" => "light", "dark" => "dark"],
    "ash-device" => ["name" => "Ash (match my device)", "colour" => "ash", "light" => "ash-light", "dark" => "ash"],
    "midnight-device" => ["name" => "Midnight Blue (match my device)", "colour" => "midnight", "light" => "midnight-light", "dark" => "midnight"],
    "forest-device" => ["name" => "Forest (match my device)", "colour" => "forest", "light" => "forest-light", "dark" => "forest"],
    "dusk-device" => ["name" => "Dusk (match my device)", "colour" => "dusk", "light" => "dusk-light", "dark" => "dusk"],
    "crimson-device" => ["name" => "Crimson (match my device)", "colour" => "crimson", "light" => "crimson-light", "dark" => "crimson"],
    "sepia-device" => ["name" => "Sepia (match my device)", "colour" => "sepia", "light" => "sepia", "dark" => "sepia-dark"],
    "mint-device" => ["name" => "Mint (match my device)", "colour" => "mint", "light" => "mint", "dark" => "mint-dark"],
    "rose-device" => ["name" => "Rose (match my device)", "colour" => "rose", "light" => "rose", "dark" => "rose-dark"],
];

/** A colour's "Match my device" choice, which says what its light and dark versions are */
function themeDeviceForColour(string $colour): array
{
    foreach (THEME_DEVICES as $device) {
        if ($device["colour"] === $colour) return $device;
    }
    throw new LogicException("The colour " . $colour . " has no Match my device choice");
}

/**
 * Every choice a user can make, in the order offered: colour by colour, each colour's "Match my device" first,
 * then its versions. The plain "Match my device" comes first of all. A device choice's scheme is null.
 */
function themeChoices(): array
{
    $choices = [];
    foreach (array_keys(THEME_COLOURS) as $colour) {
        foreach (THEME_DEVICES as $key => $device) {
            if ($device["colour"] === $colour) $choices[$key] = $device + ["label" => "Match my device", "scheme" => null];
        }
        foreach (THEMES as $key => $theme) {
            if ($theme["colour"] === $colour) $choices[$key] = $theme;
        }
    }
    return $choices;
}

/** The choices grouped by colour, for the account page's picker: colour => [name, choices] */
function themeColours(): array
{
    $colours = [];
    foreach (THEME_COLOURS as $colour => $name) $colours[$colour] = ["name" => $name, "choices" => []];
    foreach (themeChoices() as $key => $choice) $colours[$choice["colour"]]["choices"][$key] = $choice;
    return $colours;
}

/**
 * The theme a user has chosen and what to show for it. A user who has never chosen one (users_theme is NULL) gets
 * Light or Dark from users_dark_mode, as before themes. For a "Match my device" choice the server can't know the
 * device's setting, so it shows the light or dark version users_dark_mode last said, and the page's first script
 * corrects it before anything is drawn. "next" is what the top bar's light/dark button moves to: from a device
 * choice, the colour's version opposite to the one shown.
 *
 * @return array{choice: string, shown: string, scheme: string, next: string}
 */
function themeForUser(?array $user): array
{
    $darkMode = !empty($user['users_dark_mode']);
    $choice = $user['users_theme'] ?? null;
    if (!is_string($choice) || !array_key_exists($choice, themeChoices())) $choice = $darkMode ? "dark" : "light";
    if (isset(THEME_DEVICES[$choice])) {
        $device = THEME_DEVICES[$choice];
        $shown = $darkMode ? $device["dark"] : $device["light"];
        $next = $darkMode ? $device["light"] : $device["dark"];
    } else {
        $shown = $choice;
        $next = THEMES[$choice]["next"];
    }
    return ["choice" => $choice, "shown" => $shown, "scheme" => THEMES[$shown]["scheme"], "next" => $next];
}

/**
 * What the mobile app's light/dark switch (account/theme.php's `dark`) does to a user's choice: a theme of the
 * scheme asked for stays as it is; otherwise the user moves to their colour's version in that scheme (Black's
 * light version is Light). Returns null, which clears the choice as before themes, for a user who has never
 * chosen or has the plain "Match my device".
 */
function themeForDarkSwitch(?string $choice, bool $dark): ?string
{
    if ($choice === null || $choice === THEME_DEVICE) return null;
    if (isset(THEMES[$choice])) {
        if (THEMES[$choice]["scheme"] === ($dark ? "dark" : "light")) return $choice;
        $device = themeDeviceForColour(THEMES[$choice]["colour"]);
    } elseif (isset(THEME_DEVICES[$choice])) {
        $device = THEME_DEVICES[$choice];
    } else {
        return null;
    }
    return $dark ? $device["dark"] : $device["light"];
}
