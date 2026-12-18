<?php
/**
 * The themes a user can choose on their account page, in the order they're offered.
 *
 * Each key is a block of colours in static-assets/css/themes.css ([data-theme="key"]); "scheme" says whether the
 * theme is light or dark, which decides AdminLTE's dark mode, the top bar and the logo, and what users_dark_mode
 * (which the mobile app reads) is set to. To add a theme, add it here and add its block to themes.css: a static
 * test checks every theme here has a complete block with the same scheme, and that its colours are readable.
 *
 * THEME_DEVICE ("Match my device") isn't a set of colours: it shows Light or Dark, as the device is set.
 */
const THEMES = [
    "light" => ["name" => "Light", "scheme" => "light"],
    "ash" => ["name" => "Ash", "scheme" => "dark"],
    "dark" => ["name" => "Dark", "scheme" => "dark"],
    "black" => ["name" => "Black", "scheme" => "dark"],
    "midnight" => ["name" => "Midnight Blue", "scheme" => "dark"],
    "forest" => ["name" => "Forest", "scheme" => "dark"],
    "dusk" => ["name" => "Dusk", "scheme" => "dark"],
    "crimson" => ["name" => "Crimson", "scheme" => "dark"],
    "sepia" => ["name" => "Sepia", "scheme" => "light"],
    "mint" => ["name" => "Mint", "scheme" => "light"],
    "rose" => ["name" => "Rose", "scheme" => "light"],
];
const THEME_DEVICE = "device";
// What "Match my device" shows when the device is set to light, and to dark
const THEME_DEVICE_LIGHT = "light";
const THEME_DEVICE_DARK = "dark";

/** Every choice a user can make, in the order offered: "Match my device" first, then the themes */
function themeChoices(): array
{
    return array_merge([THEME_DEVICE => ["name" => "Match my device", "scheme" => null]], THEMES);
}

/**
 * The theme a user has chosen and what to show for it. A user who has never chosen one (users_theme is NULL) gets
 * Light or Dark from users_dark_mode, as before themes. For "Match my device" the server can't know the device's
 * setting, so it shows the light or dark one users_dark_mode last said, and the page's first script corrects it
 * before anything is drawn.
 *
 * @return array{choice: string, shown: string, scheme: string}
 */
function themeForUser(?array $user): array
{
    $darkMode = !empty($user['users_dark_mode']);
    $choice = $user['users_theme'] ?? null;
    if (!is_string($choice) || !array_key_exists($choice, themeChoices())) $choice = $darkMode ? "dark" : "light";
    $shown = $choice === THEME_DEVICE ? ($darkMode ? THEME_DEVICE_DARK : THEME_DEVICE_LIGHT) : $choice;
    return ["choice" => $choice, "shown" => $shown, "scheme" => THEMES[$shown]["scheme"]];
}
