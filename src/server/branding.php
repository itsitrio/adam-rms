<?php
require_once __DIR__ . '/../common/headSecure.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Branding", "BREADCRUMB" => false];

if (!$AUTH->serverPermissionCheck("CONFIG:SET")) die($TWIG->render('404.twig', $PAGEDATA));

// The white-label settings are the config's "Branding" group (libs/Branding/branding.php), saved like the configuration page's
$update = true;
if (isset($_POST['changingBranding']) and $_POST['changingBranding'] == "true") {
	$update = $CONFIGCLASS->formArrayProcess($_POST, "Branding");
	if (!is_array($update)) {
		header("Location: " . $CONFIG['ROOTURL'] . "/server/branding.php?saved");
		die();
	}
}

$PAGEDATA["form"] = array_filter($CONFIGCLASS->formArrayBuild(), function ($field) {
	return $field['form']['group'] === "Branding";
});
$PAGEDATA["errors"] = is_array($update) ? $update : [];
// After a refused save, the boxes keep what was typed, so it can be corrected (nothing was saved)
if (is_array($update)) {
	foreach ($PAGEDATA["form"] as $key => $field) {
		if (isset($_POST[$key]) and is_string($_POST[$key])) $PAGEDATA["form"][$key]["value"] = $_POST[$key];
	}
}
$PAGEDATA["saved"] = isset($_GET['saved']);
$PAGEDATA["builtIn"] = [];
foreach (BRANDING_IMAGES as $key => $path) {
	$PAGEDATA["builtIn"][$key] = $path === null ? null : $CONFIG['ROOTURL'] . $path;
}
$PAGEDATA["fallbacks"] = BRANDING_FALLBACKS;

echo $TWIG->render('server/branding.twig', $PAGEDATA);
