<?php
// Shared loading for index.php, favicon.php and icon.php

require_once __DIR__ . '/network.class.php';
require_once __DIR__ . '/rule.class.php';
require_once __DIR__ . '/traefik.class.php';
require_once __DIR__ . '/route.class.php';
require_once __DIR__ . '/favIcon.class.php';

function loadConfig(): array {
	$config = json_decode((string) @file_get_contents(__DIR__ . '/../config.json'), true);
	if (!is_array($config)) {
		http_response_code(500);
		exit('config.json introuvable ou invalide');
	}
	// icon cache outside the web root; a relative path starts from the site folder
	$cacheDir = (string) ($config['cacheDir'] ?? FavIcon::DEFAULT_CACHE_DIR);
	FavIcon::setCacheDir(str_starts_with($cacheDir, '/') ? $cacheDir : dirname(__DIR__) . '/' . $cacheDir);
	return $config;
}

/**
 * Routes visible to the current client, indexed by "type-name" (e.g. "http-jeedom@docker").
 *
 * @param string|null $onlyId build a single route only (used by favicon.php)
 * @return Route[]
 */
function collectRoutes(array $config, Traefik $traefik, ?string $onlyId = null): array {
	$clientIp = Network::clientIp($config['trustedProxies'] ?? Network::DEFAULT_TRUSTED_PROXIES);
	$entrypoints = $traefik->getEntrypointList();
	$routes = array();
	foreach (["http", "tcp"] as $typeRouter) {
		if ($onlyId !== null && !str_starts_with($onlyId, $typeRouter . '-')) {
			continue;
		}
		$listRouter = $traefik->getRouterList($typeRouter);
		if ($onlyId !== null) {
			$name = substr($onlyId, strlen($typeRouter) + 1);
			$listRouter = isset($listRouter[$name]) ? [$name => $listRouter[$name]] : [];
		} else {
			$traefik->preloadServices($typeRouter);
		}
		if (!$listRouter) {
			continue;
		}
		$listMiddleware = $traefik->getMiddlewareList($typeRouter);
		foreach ($listRouter as $key => $router) {
			$debug = !empty($config["debug"]["enabled"]) && ($config["debug"]["router"] ?? '') == $key;
			$route = new Route($typeRouter, $router, $listMiddleware, $config[$typeRouter]["ignoreMiddleware"] ?? [], $clientIp, $debug);
			if (!$route->checkIfUserIsPermit()) {
				continue;
			}
			if (!$route->buildLinkURL($entrypoints, $config["entryPointName"])) {
				continue;
			}
			$route->checkIfServiceIsUp($traefik);
			$routes[$typeRouter . "-" . $key] = $route;
		}
	}
	return $routes;
}
