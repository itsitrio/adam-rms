<?php
/*
 * White-label branding: server-wide settings (configStructureArray.php, group "Branding", set on server/branding.php)
 * that replace the built-in AdamRMS images and the login page's look. Every setting is empty by default, and empty
 * means the built-in image or look, so a server that changes nothing looks exactly as it always has.
 *
 * Images are given as web addresses (http or https), or as paths on this site starting with "/" (for files served
 * alongside AdamRMS). Only characters that are safe in an HTML attribute and inside a CSS url("...") are accepted, so
 * an address can't break out of where it is used - the check runs when a value is saved and again when it is shown.
 */

// The images that can be replaced: setting => the built-in image, relative to the site's root URL
const BRANDING_IMAGES = [
  "BRANDING_LOGIN_LOGO" => "/static-assets/img/login/logo.svg",
  "BRANDING_ICON" => "/static-assets/img/logoicon.png",
  "BRANDING_ICON_DARK" => "/static-assets/img/logoicon-white.png",
  "BRANDING_FAVICON" => "/static-assets/img/icons/favicon-32x32.png",
  "BRANDING_APP_ICON" => "/static-assets/img/icons/apple-icon-180x180.png",
  "BRANDING_LOGIN_BACKGROUND" => null,
  "BRANDING_EMAIL_LOGO" => "/static-assets/img/emailHeader/logo-emailHeaderWhite.png",
  "BRANDING_LABEL_LOGO" => "/static-assets/img/logosmall.png",
];
// Settings that are links (http or https only), and colours (#rrggbb)
const BRANDING_LINKS = ["BRANDING_LOGIN_ABOUT_URL", "BRANDING_LOGIN_LINK_URL"];
const BRANDING_COLOURS = ["BRANDING_LOGIN_BACKGROUND_COLOUR"];
// An image used in place of another's built-in one when it isn't set itself
const BRANDING_FALLBACKS = [
  "BRANDING_ICON_DARK" => "BRANDING_ICON",
  "BRANDING_APP_ICON" => "BRANDING_FAVICON",
];

/** Whether $value is an image address the branding settings accept: http(s), or a path on this site */
function brandingValidImageUrl($value): bool
{
  if (!is_string($value) or $value === "" or strlen($value) > 500) return false;
  // RFC 3986's characters, less the quotes, brackets and backslash that could end an attribute or a CSS url()
  if (!preg_match('/^[A-Za-z0-9\-._~:\/?#@!$&*+,;=%]+$/', $value)) return false;
  if (str_starts_with($value, "/")) return !str_starts_with($value, "//");
  if (!preg_match('/^https?:\/\//i', $value)) return false;
  return filter_var($value, FILTER_VALIDATE_URL) !== false and in_array(strtolower(parse_url($value, PHP_URL_SCHEME) ?? ""), ["http", "https"], true);
}

/** Whether $value is a link the branding settings accept: http or https only */
function brandingValidLink($value): bool
{
  if (!is_string($value) or $value === "" or strlen($value) > 500) return false;
  if (!preg_match('/^https?:\/\//i', $value) or preg_match('/[\s"\'<>\\\\]/', $value)) return false;
  return filter_var($value, FILTER_VALIDATE_URL) !== false and in_array(strtolower(parse_url($value, PHP_URL_SCHEME) ?? ""), ["http", "https"], true);
}

/** Whether $value is a colour the branding settings accept: #rrggbb */
function brandingValidColour($value): bool
{
  return is_string($value) and preg_match('/^#[0-9A-Fa-f]{6}$/', $value) === 1;
}

/** A branding setting's own value, if it has a usable one: null if it isn't set (or isn't valid) */
function brandingSetting(string $key): ?string
{
  global $CONFIG;
  $value = $CONFIG[$key] ?? null;
  if (!is_string($value) or $value === "") return null;
  if (array_key_exists($key, BRANDING_IMAGES)) return brandingValidImageUrl($value) ? $value : null;
  if (in_array($key, BRANDING_LINKS, true)) return brandingValidLink($value) ? $value : null;
  if (in_array($key, BRANDING_COLOURS, true)) return brandingValidColour($value) ? $value : null;
  return $value;
}

/** Whether a branding image has been replaced (by itself, or by the setting it falls back to) */
function brandingIsCustom(string $key): bool
{
  if (brandingSetting($key) !== null) return true;
  return isset(BRANDING_FALLBACKS[$key]) and brandingSetting(BRANDING_FALLBACKS[$key]) !== null;
}

/**
 * The full address of a branding image: its own setting, the setting it falls back to, or the built-in image (null
 * if there is none, as for the login background). Paths on this site get the root URL in front, so they work in emails.
 */
function brandingImage(string $key): ?string
{
  global $CONFIG;
  $value = brandingSetting($key);
  if ($value === null and isset(BRANDING_FALLBACKS[$key])) $value = brandingSetting(BRANDING_FALLBACKS[$key]);
  if ($value === null) $value = BRANDING_IMAGES[$key] ?? null;
  if ($value === null) return null;
  return str_starts_with($value, "/") ? ($CONFIG['ROOTURL'] ?? "") . $value : $value;
}

/** The origins (scheme://host[:port]) of the branding images on other sites, for the Content-Security-Policy's img-src */
function brandingImageOrigins(): array
{
  $origins = [];
  foreach (array_keys(BRANDING_IMAGES) as $key) {
    $value = brandingSetting($key);
    if ($value === null or str_starts_with($value, "/")) continue;
    $parts = parse_url($value);
    if (!isset($parts['scheme'], $parts['host']) or !preg_match('/^[A-Za-z0-9.\-]+$/', $parts['host'])) continue;
    $origin = strtolower($parts['scheme']) . "://" . strtolower($parts['host']) . (isset($parts['port']) ? ":" . intval($parts['port']) : "");
    if (!in_array($origin, $origins, true)) $origins[] = $origin;
  }
  return $origins;
}

/** A config structure entry for a branding image */
function brandingImageConfig(string $name, string $description): array
{
  return [
    "form" => [
      "type" => "text",
      "default" => function () {
        return null;
      },
      "name" => $name,
      "group" => "Branding",
      "description" => $description,
      "required" => false,
      "maxlength" => 500,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        if (brandingValidImageUrl($value)) return ["valid" => true, "value" => $value, "error" => null];
        return ["valid" => false, "value" => null, "error" => "Enter an http:// or https:// address, or a path on this site starting with /. Quotes, brackets, spaces and backslashes aren't allowed."];
      },
    ],
    "specialRequest" => false,
    "default" => null,
    "envFallback" => false,
  ];
}
