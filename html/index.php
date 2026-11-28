<?php

require_once __DIR__ . "/class/bootstrap.php";

$config = loadConfig();
$traefik = new Traefik($config);
$cacheWritable = FavIcon::isCacheWritable();

$routersList = array();
foreach (collectRoutes($config, $traefik) as $id => $route) {
	$info = $route->getLinkInfo();
	$info["favicon"] = FavIcon::getCached($route->getName());
	// recherche à lancer par le navigateur : service UP, pas d'icône en cache, pas d'échec récent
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

# données transmises au client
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

# injection des données dans la page (avant le script, après le doctype)
header("Content-Type: text/html; charset=utf-8");
echo str_replace(
	"<!-- APP_DATA -->",
	'<script id="app-data" type="application/json">' . $json . '</script>',
	file_get_contents(__DIR__ . "/template/index.html")
);
