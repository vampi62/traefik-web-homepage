<?php
// Recherche le favicon d'un seul routeur : favicon.php?router=http-jeedom@docker[&force=1]
// Le navigateur appelle cet endpoint en parallèle pour chaque tuile sans icône.

ini_set("display_errors", "0"); // un warning ne doit jamais corrompre la réponse JSON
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
// mêmes filtres que la page (exclusions, middlewares d'accès) : impossible de viser un routeur masqué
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
	reply(200, ["favicon" => $cached]); // service arrêté : rien à interroger
}
if (!FavIcon::isCacheWritable()) {
	reply(503, ["favicon" => $cached, "error" => "cache non accessible en écriture : " . FavIcon::getCacheDir()]);
}

$favIcon = new FavIcon($route->getFaviconTarget(), $name, $traefik->getHost(), $route->isDebug());
// en cas d'échec d'un rafraîchissement, on conserve l'ancienne icône
reply(200, ["favicon" => $favIcon->updateFavicon() ?? $cached]);
