<?php
/*
 * White-label branding: server-wide settings (configStructureArray.php, group "Branding", set on server/branding.php)
 * that replace the built-in AnthroRMS images and the login page's look. Every setting is empty by default, and empty
 * means the built-in image or look, so a server that changes nothing looks exactly as it always has.
 *
 * Images are uploaded on the Branding page (kept in the brandingImages table and served by api/branding/image.php,
 * so they are a path on this site), or given as web addresses (http or https) or as paths on this site starting
 * with "/" (for files served alongside AnthroRMS). Only characters that are safe in an HTML attribute and inside a CSS url("...") are accepted, so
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

// The login page's layouts: the setting's option => the layout's name in the login template's CSS classes. The first is the default
const BRANDING_LOGIN_LAYOUTS = [
  "Box in the centre" => "centre",
  "Box on the left" => "left",
  "Box on the right" => "right",
  "Panel on the left" => "panel-left",
  "Panel on the right" => "panel-right",
];
// Images uploaded on the Branding page are kept in the brandingImages table and served by api/branding/image.php
const BRANDING_UPLOAD_MAX_BYTES = 4194304; // 4MB
const BRANDING_UPLOAD_PATH = "/api/branding/image.php?i=";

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

/** The login page's layout, as a name from BRANDING_LOGIN_LAYOUTS: "centre" unless another is chosen */
function brandingLoginLayout(): string
{
  global $CONFIG;
  $value = $CONFIG['BRANDING_LOGIN_LAYOUT'] ?? null;
  return (is_string($value) and isset(BRANDING_LOGIN_LAYOUTS[$value])) ? BRANDING_LOGIN_LAYOUTS[$value] : "centre";
}

/**
 * The kind of image an uploaded file is, worked out from its contents rather than its name or what the browser said:
 * its Content-Type, or null if it isn't one the Branding page takes (PNG, JPEG, GIF, WebP, ICO or SVG).
 */
function brandingUploadType(string $bytes): ?string
{
  if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) $type = "image/png";
  elseif (str_starts_with($bytes, "\xff\xd8\xff")) $type = "image/jpeg";
  elseif (str_starts_with($bytes, "GIF87a") or str_starts_with($bytes, "GIF89a")) $type = "image/gif";
  elseif (str_starts_with($bytes, "RIFF") and substr($bytes, 8, 4) === "WEBP") $type = "image/webp";
  elseif (str_starts_with($bytes, "\x00\x00\x01\x00")) return strlen($bytes) > 22 ? "image/x-icon" : null;
  else {
    // An SVG is XML text whose root element is <svg>, after an optional byte order mark, declaration, doctype and comments
    if (!mb_check_encoding($bytes, "UTF-8")) return null;
    $start = preg_replace('/^\xEF\xBB\xBF/', '', substr($bytes, 0, 4096));
    $start = preg_replace('/^\s*(<\?xml[^>]*\?>\s*)?(<!--.*?-->\s*)*(<!DOCTYPE[^>\[]*(\[[^\]]*\])?[^>]*>\s*)?(<!--.*?-->\s*)*/si', '', $start);
    return preg_match('/^<svg[\s>]/i', $start) === 1 ? "image/svg+xml" : null;
  }
  // The rest must be pictures PHP can read the size of, so a file that only starts like one is refused
  $size = @getimagesizefromstring($bytes);
  return ($size !== false and $size[0] > 0 and $size[1] > 0) ? $type : null;
}

/** The tokens of the uploaded images (brandingImages_token) that the given branding values use */
function brandingUploadTokensIn(array $values): array
{
  $tokens = [];
  foreach ($values as $value) {
    if (is_string($value) and str_starts_with($value, BRANDING_UPLOAD_PATH) and preg_match('/^[a-f0-9]{32}$/', substr($value, strlen(BRANDING_UPLOAD_PATH)))) $tokens[] = substr($value, strlen(BRANDING_UPLOAD_PATH));
  }
  return array_values(array_unique($tokens));
}

/** Whether $value is the path of an uploaded image that is still stored (a path that isn't an upload's is not) */
function brandingUploadStored($value): bool
{
  global $DBLIB;
  $tokens = brandingUploadTokensIn([$value]);
  if (count($tokens) !== 1) return false;
  $DBLIB->where("brandingImages_token", $tokens[0]);
  $DBLIB->where("brandingImages_deleted", 0);
  $DBLIB->where("brandingImages_data IS NOT NULL");
  return (bool) $DBLIB->getValue("brandingImages", "COUNT(*)");
}

/**
 * Releases the uploaded images that none of the given branding values use: ones that were replaced or cleared, and
 * ones uploaded but never saved. The record of the upload is kept, marked deleted, and the file itself is cleared.
 */
function brandingReleaseUnusedUploads(array $values): void
{
  global $DBLIB;
  $inUse = brandingUploadTokensIn($values);
  if (count($inUse) > 0) $DBLIB->where("brandingImages_token", $inUse, "NOT IN");
  $DBLIB->where("brandingImages_deleted", 0);
  $DBLIB->update("brandingImages", ["brandingImages_deleted" => 1, "brandingImages_data" => null]);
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
        if (is_string($value) and str_starts_with($value, BRANDING_UPLOAD_PATH) and !brandingUploadStored($value)) return ["valid" => false, "value" => null, "error" => "That uploaded image is no longer stored. Upload it again."];
        if (brandingValidImageUrl($value)) return ["valid" => true, "value" => $value, "error" => null];
        return ["valid" => false, "value" => null, "error" => "Upload an image, or enter an http:// or https:// address, or a path on this site starting with /. Quotes, brackets, spaces and backslashes aren't allowed."];
      },
    ],
    "specialRequest" => false,
    "default" => null,
    "envFallback" => false,
  ];
}
