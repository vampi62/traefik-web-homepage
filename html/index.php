<?php

require_once __DIR__ . "/class/bootstrap.php";

$config = loadConfig();
$traefik = new Traefik($config);
$cacheWritable = FavIcon::isCacheWritable();

$routersList = array();
foreach (collectRoutes($config, $traefik) as $id => $route) {
	$info = $route->getLinkInfo();
	$info["favicon"] = FavIcon::getCached($route->getName());
	// lookup to be started by the browser: service UP, no cached icon, no recent failure
	$info["faviconPending"] = $cacheWritable && $info["up"] && $info["favicon"] === null && !FavIcon::hasRecentMiss($route->getName());
	$routersList[$id] = $info;
}

$errors = array();
if ($traefik->getLastError() !== "") {
	$errors[] = $traefik->getLastError();
}
if (!$cacheWritable) {
	$errors[] = "Le cache des icônes (" . FavIcon::getCacheDir() . ") n'est pas accessible en écriture : les icônes ne peuvent pas être enregistrées.";
}

# data passed to the client
$appData = array(
	"routers" => $routersList,
	"config" => array(
		"enableCategories" => $config["enableCategories"] ?? false,
		"categories" => $config["categories"] ?? array(),
		"debug" => !empty($config["debug"]["enabled"]),
	),
	"errors" => $errors,
);
$json = json_encode($appData, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

# inject the data into the page (before the script, after the doctype)
header("Content-Type: text/html; charset=utf-8");
echo str_replace(
	"<!-- APP_DATA -->",
	'<script id="app-data" type="application/json">' . $json . '</script>',
	file_get_contents(__DIR__ . "/template/index.html")
);
