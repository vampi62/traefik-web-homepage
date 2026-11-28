<?php
// Looks up the favicon of a single router: favicon.php?router=http-jeedom@docker[&force=1]
// The browser calls this endpoint in parallel for each tile without an icon.

ini_set("display_errors", "0"); // a warning must never corrupt the JSON response
header("Content-Type: application/json; charset=utf-8");
header("Cache-Control: no-store");

require_once __DIR__ . "/class/bootstrap.php";

function reply(int $code, array $body): void {
	http_response_code($code);
	echo json_encode($body, JSON_UNESCAPED_SLASHES);
	exit;
}

$id = (string) ($_GET["router"] ?? "");
$force = ($_GET["force"] ?? "") === "1";
if (!preg_match('/^(http|tcp)-[\w@.\-]+$/', $id)) {
	reply(400, ["error" => "router invalide"]);
}

$config = loadConfig();
$traefik = new Traefik($config);
// same filters as the page (exclusions, access middlewares): a hidden router cannot be targeted
$route = collectRoutes($config, $traefik, $id)[$id] ?? null;
if ($route === null) {
	reply(404, ["error" => "router inconnu"]);
}

$name = $route->getName();
$cached = FavIcon::getCached($name);
if (!$force && ($cached !== null || FavIcon::hasRecentMiss($name))) {
	reply(200, ["favicon" => $cached]);
}
if (!$route->getLinkInfo()["up"]) {
	reply(200, ["favicon" => $cached]); // service is down: nothing to query
}
if (!FavIcon::isCacheWritable()) {
	reply(503, ["favicon" => $cached, "error" => "cache non accessible en écriture : " . FavIcon::getCacheDir()]);
}

$favIcon = new FavIcon($route->getFaviconTarget(), $name, $traefik->getHost(), $route->isDebug());
// if a refresh fails, keep the previous icon
reply(200, ["favicon" => $favIcon->updateFavicon() ?? $cached]);
