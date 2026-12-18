<?php
require_once __DIR__ . '/../common/headSecure.php';

$PAGEDATA['pageConfig'] = ["TITLE" => "Business Settings", "BREADCRUMB" => false];

//Settings has no page of its own: this opens the first section the user may see (see settingsMenu())
$menu = settingsMenu();
if (count($menu) < 1) die($TWIG->render('404.twig', $PAGEDATA));
header("Location: " . $menu[0]['sections'][0]['url']);
