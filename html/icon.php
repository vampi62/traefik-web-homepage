<?php
// Sert une icône du cache (situé hors de la racine web) : icon.php?n=jeedom@docker&v=<date>

ini_set("display_errors", "0");
require_once __DIR__ . "/class/bootstrap.php";

loadConfig();
$cached = FavIcon::findCached((string) ($_GET["n"] ?? "")); // nom assaini par FavIcon::cacheKey()
if ($cached === null) {
	http_response_code(404);
	exit;
}

$etag = '"' . $cached["mtime"] . "-" . $cached["size"] . '"';
header("Content-Type: " . $cached["type"]);
header("X-Content-Type-Options: nosniff");
// un SVG ouvert directement ne peut exécuter aucun script
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox");
header("ETag: " . $etag);
// l'URL contient la date du fichier : elle change à chaque nouvelle icône
header(($_GET["v"] ?? "") === (string) $cached["mtime"] ? "Cache-Control: public, max-age=31536000, immutable" : "Cache-Control: no-cache");
if (trim($_SERVER["HTTP_IF_NONE_MATCH"] ?? "") === $etag) {
	http_response_code(304);
	exit;
}
header("Content-Length: " . $cached["size"]);
readfile($cached["file"]);
