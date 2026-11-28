<?php
class Route {

	private string $_type; // http | tcp
	private array $_route = array();
	private array $_traefikMiddlewarelist = array();
	private array $_configIgnoreMiddlewarelist = array();
	private string $_routerUrl = "";
	private bool $_debugModule = false;
	private bool $_serviceIsUp = false; // validate with function checkIfServiceIsUp, return if the service is up in traefik
	private string $_backendUrl = ""; // url du premier serveur UP du service
	private bool $_passHostHeader = true;
	private bool $_middlewareAccessValid = false; // validate with function checkIfUserIsPermit, return if user can view the router
	private string $_internalUrlPath = "";
	private array $_entryPointPorts = array(); // port public => port d'écoute de Traefik
	private string $_clientIp;
	private array $_logMessage = ["middleware" => array()];


	// build object
	public function __construct(string $type, array $route, array $traefikMiddlewarelist, array $configIgnoreMiddlewarelist, string $clientIp, bool $debugModule) {
		$this->_type = $type;
		$this->_route = $route;
		$this->_traefikMiddlewarelist = $traefikMiddlewarelist;
		$this->_configIgnoreMiddlewarelist = $configIgnoreMiddlewarelist;
		$this->_clientIp = $clientIp;
		$this->_debugModule = $debugModule;
	}

	public function __destruct() {
		if ($this->_debugModule) {
			error_log("log for router " . $this->_route['name'] . " (client " . $this->_clientIp . ") : " . json_encode($this->_logMessage));
		}
	}

	public function getName(): string {
		return $this->_route['name'];
	}

	public function isDebug(): bool {
		return $this->_debugModule;
	}

	// un nom sans "@provider" désigne un objet du même provider que son parent
	private static function _qualifyName(string $name, string $provider): string {
		return ($name === '' || str_contains($name, '@') || $provider === '') ? $name : $name . '@' . $provider;
	}

	private function _findMiddleware(string $name, string $provider): ?array {
		return $this->_traefikMiddlewarelist[$name] ?? $this->_traefikMiddlewarelist[self::_qualifyName($name, $provider)] ?? null;
	}

	private function _log(string $middleware, bool $result, string $message): bool {
		$this->_logMessage["middleware"][$middleware] = ["result" => $result, "message" => "middleware '" . $middleware . "' " . $message];
		return $result;
	}

	private function _searchMiddleware(string $searchMiddle, string $provider): bool {
		$middle = $this->_findMiddleware($searchMiddle, $provider);
		if ($middle === null) {
			return $this->_log($searchMiddle, false, "not found");
		}
		$fullName = $middle['name'] ?? self::_qualifyName($searchMiddle, $provider);
		if (in_array($searchMiddle, $this->_configIgnoreMiddlewarelist, true) || in_array($fullName, $this->_configIgnoreMiddlewarelist, true)) {
			return $this->_log($searchMiddle, false, "in ignore list");
		}
		switch ($middle["type"] ?? '') {
			case "chain":
				if (!is_array($middle['chain']['middlewares'] ?? null)) {
					return $this->_log($searchMiddle, false, "in error");
				}
				foreach ($middle['chain']['middlewares'] as $middleware) {
					if (!$this->_searchMiddleware($middleware, $middle['provider'] ?? $provider)) {
						return $this->_log($searchMiddle, false, "stoped");
					}
				}
				break;
			case "ipallowlist":
			case "ipwhitelist":
				$ranges = $middle[$middle["type"] === "ipallowlist" ? 'ipAllowList' : 'ipWhiteList']['sourceRange'] ?? null;
				if (!is_array($ranges)) {
					return $this->_log($searchMiddle, false, "in error");
				}
				if (!Network::inList($this->_clientIp, $ranges)) {
					return $this->_log($searchMiddle, false, "ip not match");
				}
				break;
			default:
				break;
		}
		return $this->_log($searchMiddle, true, "finish");
	}

	public function checkIfUserIsPermit(): bool {
		$this->_middlewareAccessValid = true;
		foreach ($this->_route['middlewares'] ?? [] as $middlewareName) {
			if (!$this->_searchMiddleware($middlewareName, $this->_route['provider'] ?? '')) {
				$this->_middlewareAccessValid = false;
				break;
			}
		}
		return $this->_middlewareAccessValid;
	}

	// recherche le premier serveur UP du service (en suivant les services weighted / mirroring / failover)
	public function checkIfServiceIsUp(Traefik $traefik): bool {
		$serviceName = self::_qualifyName((string) ($this->_route['service'] ?? ''), $this->_route['provider'] ?? '');
		$this->_backendUrl = $this->_resolveBackend($traefik, $serviceName);
		$this->_serviceIsUp = $this->_backendUrl !== '';
		return $this->_serviceIsUp;
	}

	private function _resolveBackend(Traefik $traefik, string $serviceName, int $depth = 0): string {
		$service = ($serviceName === '' || $depth > 3) ? null : $traefik->getService($this->_type, $serviceName);
		if ($service === null) {
			return '';
		}
		if (isset($service['loadBalancer'])) {
			$this->_passHostHeader = (bool) ($service['loadBalancer']['passHostHeader'] ?? true);
			if (empty($service['serverStatus'])) {
				$server = $service['loadBalancer']['servers'][0] ?? [];
				return $this->_normalizeBackend((string) ($server['url'] ?? $server['address'] ?? ''));
			}
			$upServers = array_keys($service['serverStatus'], 'UP', true);
			return $this->_normalizeBackend((string) ($upServers[0] ?? ''));
		}
		$children = match (true) {
			isset($service['weighted']) => array_column($service['weighted']['services'] ?? [], 'name'),
			isset($service['mirroring']) => [$service['mirroring']['service'] ?? ''],
			isset($service['failover']) => [$service['failover']['service'] ?? '', $service['failover']['fallback'] ?? ''],
			default => [],
		};
		foreach ($children as $child) {
			$url = $this->_resolveBackend($traefik, self::_qualifyName((string) $child, $service['provider'] ?? ''), $depth + 1);
			if ($url !== '') {
				return $url;
			}
		}
		return '';
	}

	// les serveurs TCP sont donnés sous forme "ip:port" : on ajoute le schéma
	private function _normalizeBackend(string $server): string {
		if ($server === '' || str_contains($server, '://')) {
			return $server;
		}
		return (!empty($this->_route['tls']['passthrough']) ? 'https://' : 'http://') . $server;
	}

	private static function _addressPort(string $address): ?int {
		return preg_match('/:(\d+)(?:\/\w+)?$/', $address, $m) ? (int) $m[1] : null;
	}

	// construit le lien à partir de la règle ; false si le client ne peut pas atteindre ce routeur
	public function buildLinkURL(array $entrypointsList, array $entrypointName): bool {
		$parts = TraefikRule::evaluate((string) ($this->_route['rule'] ?? ''), $this->_clientIp);
		if ($parts === null) {
			return false;
		}
		$url = (isset($this->_route['tls']) ? 'https://' : 'http://');
		// si pas de host, on prend le nom de domaine de la session
		$url .= $parts['host'] ?? ($_SERVER['HTTP_HOST'] ?? 'localhost');
		// ports d'écoute de Traefik pour les ports publics standards (utilisés pour joindre le service via Traefik)
		foreach (['http' => 80, 'https' => 443] as $scheme => $publicPort) {
			$port = self::_addressPort($entrypointsList[$entrypointName[$scheme] ?? '']['address'] ?? '');
			if ($port !== null) {
				$this->_entryPointPorts[$publicPort] = $port;
			}
		}
		// si l'entrypoint n'est pas l'entrypoint http ou https, on ajoute son port
		$routeEntryPoints = $this->_route['entryPoints'] ?? [];
		if (!in_array($entrypointName['https'], $routeEntryPoints) && !in_array($entrypointName['http'], $routeEntryPoints)) {
			foreach ($routeEntryPoints as $entryPoint) {
				$port = self::_addressPort($entrypointsList[$entryPoint]['address'] ?? '');
				if ($port !== null) {
					$url .= ':' . $port;
					$this->_entryPointPorts[$port] = $port;
					break;
				}
			}
		}
		if (isset($parts['path'])) {
			$url .= $parts['path'];
			$this->_internalUrlPath = $parts['path'];
		}
		if (!empty($parts['query'])) {
			$url .= '?' . implode('&', $parts['query']);
		}
		$this->_routerUrl = $url;
		return true;
	}

	// middlewares appliqués par le routeur, chaînes dépliées
	private function _effectiveMiddlewares(array $names, string $provider, int $depth = 0): array {
		$list = [];
		foreach ($names as $name) {
			$middleware = $this->_findMiddleware((string) $name, $provider);
			if ($middleware === null) {
				continue;
			}
			if (($middleware['type'] ?? '') === 'chain' && $depth < 5) {
				array_push($list, ...$this->_effectiveMiddlewares($middleware['chain']['middlewares'] ?? [], $middleware['provider'] ?? $provider, $depth + 1));
			} else {
				$list[] = $middleware;
			}
		}
		return $list;
	}

	// true : Traefik retire le préfixe avant le backend ; null : réécriture non modélisée
	private function _stripsPrefix(): ?bool {
		if ($this->_internalUrlPath === '') {
			return false;
		}
		$path = rtrim($this->_internalUrlPath, '/') . '/';
		foreach ($this->_effectiveMiddlewares($this->_route['middlewares'] ?? [], $this->_route['provider'] ?? '') as $middleware) {
			$type = $middleware['type'] ?? '';
			if (in_array($type, ['stripprefixregex', 'replacepath', 'replacepathregex', 'addprefix'], true)) {
				return null;
			}
			foreach ($type === 'stripprefix' ? $middleware['stripPrefix']['prefixes'] ?? [] : [] as $prefix) {
				if (str_starts_with($path, rtrim($prefix, '/') . '/')) {
					return true;
				}
			}
		}
		return false;
	}

	// informations nécessaires à la recherche du favicon (voir FavIcon)
	public function getFaviconTarget(): array {
		return array(
			'publicUrl' => $this->_routerUrl,
			'backendUrl' => $this->_backendUrl,
			'pathPrefix' => $this->_internalUrlPath,
			'stripPrefix' => $this->_stripsPrefix(),
			'passHostHeader' => $this->_passHostHeader,
			'entryPointPorts' => $this->_entryPointPorts,
		);
	}

	public function getLinkInfo(): array {
		$info = array(
			'name' => preg_replace('/@.*/', '', $this->_route['name']),
			'url' => $this->_routerUrl,
			'up' => $this->_serviceIsUp,
		);
		if ($this->_debugModule) {
			$info['log'] = $this->_logMessage;
		}
		return $info;
	}
}
