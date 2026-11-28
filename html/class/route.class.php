<?php
class Route {

	private string $_type; // http | tcp
	private array $_route = array();
	private array $_traefikMiddlewarelist = array();
	private array $_configIgnoreMiddlewarelist = array();
	private string $_routerUrl = "";
	private bool $_debugModule = false;
	private array $_tempUrl = array(); // temp url in the build function (_checkRules and _checkCondition) and compiled in buildLinkURL
	private bool $_serviceIsUp = false; // validate with function checkIfServiceIsUp, return if the service is up in traefik
	private string $_backendUrl = ""; // url du premier serveur UP du service
	private bool $_passHostHeader = true;
	private bool $_middlewareAccessValid = false; // validate with function checkIfUserIsPermit, return if user can view the router
	private string $_internalUrlPath = "";
	private array $_entryPointPorts = array(); // port public => port d'écoute de Traefik
	private string $_clientIp;
	private array $_logMessage = ["middleware" => array()];


	// build object
	public function __construct(string $type, array $route, array $traefikMiddlewarelist, array $configIgnoreMiddlewarelist, bool $debugModule) {
		$this->_type = $type;
		$this->_route = $route;
		$this->_traefikMiddlewarelist = $traefikMiddlewarelist;
		$this->_configIgnoreMiddlewarelist = $configIgnoreMiddlewarelist;
		$this->_debugModule = $debugModule;
		$this->_clientIp = $this->_getIpAddress();
	}

	public function __destruct() {
		if ($this->_debugModule) {
			error_log("log for router " . $this->_route['name'] . " : " . json_encode($this->_logMessage));
		}
	}

	public function getName(): string {
		return $this->_route['name'];
	}

	public function isDebug(): bool {
		return $this->_debugModule;
	}

	private function _getIpAddress(): string {
		// Traefik réécrit X-Forwarded-For : le premier élément est le client.
		// L'en-tête Client-IP n'est pas filtré par Traefik (falsifiable), il est ignoré.
		if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
			return trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]);
		}
		return $_SERVER['REMOTE_ADDR'] ?? '';
	}

	// IPv4 et IPv6, avec ou sans masque CIDR
	private function _ipInRange(string $ip, string $range): bool {
		[$subnet, $bits] = array_pad(explode('/', trim($range), 2), 2, null);
		$ipBin = @inet_pton($ip);
		$subnetBin = @inet_pton($subnet);
		if ($ipBin !== false && strlen($ipBin) === 16 && strlen((string) $subnetBin) === 4
			&& str_starts_with($ipBin, str_repeat("\0", 10) . "\xff\xff")) {
			$ipBin = substr($ipBin, 12); // IPv4 mappée en IPv6 (::ffff:a.b.c.d)
		}
		if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
			return false;
		}
		$bits = $bits === null ? strlen($ipBin) * 8 : max(0, min((int) $bits, strlen($ipBin) * 8));
		$bytes = intdiv($bits, 8);
		if (strncmp($ipBin, $subnetBin, $bytes) !== 0) {
			return false;
		}
		if ($bits % 8 === 0) {
			return true;
		}
		$mask = chr((0xFF << (8 - $bits % 8)) & 0xFF);
		return ($ipBin[$bytes] & $mask) === ($subnetBin[$bytes] & $mask);
	}

	private function _parseRule($rule, $step = 0): array {
		$rule = trim($rule);
		// Gérer les parenthèses externes
		if ($step != 0 && $rule[0] === '(' && $rule[strlen($rule) - 1] === ')' && $rule[strlen($rule) - 2] !== '`') {
			$rule = substr($rule, 1, -1);
		}
		$tokens = [];
		$level = 0;
		$current = '';
		// Parcourir la chaîne caractère par caractère
		for ($i = 0; $i < strlen($rule); $i++) {
			$char = $rule[$i];
			if ($char === '(') {
				$level++;
			} elseif ($char === ')') {
				$level--;
			}
			// Détecter les "and" et "or" au niveau le plus externe
			if ($level === 0 && ($i < strlen($rule) - 1)) {
				if ($rule[$i] === '&' && $rule[$i + 1] === '&') {
					$tokens[] = trim($current);
					$tokens[] = 'and';
					$current = '';
					$i++;
					continue;
				} elseif ($rule[$i] === '|' && $rule[$i + 1] === '|') {
					$tokens[] = trim($current);
					$tokens[] = 'or';
					$current = '';
					$i++;
					continue;
				}
			}
			$current .= $char;
		}
		// Ajouter la dernière condition après la boucle
		if (!empty($current)) {
			$tokens[] = trim($current);
		}
		if (count($tokens) === 1) {
			return $tokens;
		}
		// Parcourir les tokens et appeler récursivement parseRule
		$result = [];
		for ($i = 0; $i < count($tokens); $i++) {
			if ($tokens[$i] === 'and' || $tokens[$i] === 'or') {
				$result[] = $tokens[$i];
			} else {
				$result[] = $this->_parseRule($tokens[$i], $step + 1);
			}
		}
		// Simplifier le tableau si nécessaire
		return $result;
	}

	private function _checkCondition(string $condition): bool {
		if (strpos($condition, 'HostSNI')  !== false) {
			$this->_tempUrl['host'] = preg_replace('/HostSNI\(`(.*)`\)/', '$1', $condition);
			return true;
		} elseif (strpos($condition, 'Host') !== false) {
			$this->_tempUrl['host'] = preg_replace('/Host\(`(.*)`\)/', '$1', $condition);
			return true;
		} elseif (strpos($condition, 'ClientIP') !== false) {
			return $this->_ipInRange($this->_clientIp, preg_replace('/ClientIP\(`(.*)`\)/', '$1', $condition));
		} elseif (strpos($condition, 'PathPrefix') !== false) {
			$this->_tempUrl['path'] = preg_replace('/PathPrefix\(`(.*)`\)/', '$1', $condition);
			return true;
		} elseif (strpos($condition, 'Path') !== false) {
			$this->_tempUrl['path'] = preg_replace('/Path\(`(.*)`\)/', '$1', $condition);
			return true;
		} elseif (strpos($condition, 'Query') !== false) {
			// exemple : Query(`mobile`, `true`) => $this->_tempUrl['query'] = 'mobile=true'
			$this->_tempUrl['query'] = preg_replace('/Query\(`(.*)`, `(.*)`\)/', '$1=$2', $condition);
			return true;
		}
		return false;
	}

	private function _checkRules($rule): bool {
		$result = false;
		foreach ($rule as $condition) {
			if (is_array($condition)) {
				$result = $this->_checkRules($condition);
			} else {
				if ($condition == 'and') {
					if (!$result) {
						$this->_tempUrl = [];
						continue;
					}
				} elseif ($condition == 'or') {
					if ($result) {
						break;
					}
				} else {
					$result = $this->_checkCondition($condition);
				}
			}
		}
		return $result;
	}

	// un nom sans "@provider" désigne un objet du même provider que son parent
	private static function _qualifyName(string $name, string $provider): string {
		return ($name === '' || str_contains($name, '@') || $provider === '') ? $name : $name . '@' . $provider;
	}

	private function _findMiddleware(string $name, string $provider): ?array {
		return $this->_traefikMiddlewarelist[$name] ?? $this->_traefikMiddlewarelist[self::_qualifyName($name, $provider)] ?? null;
	}

	private function _searchMiddleware(string $searchMiddle, string $provider): bool {
		$middle = $this->_findMiddleware($searchMiddle, $provider);
		if ($middle === null) {
			$this->_logMessage["middleware"][$searchMiddle] = ["result" => false, "message" => "middleware '" . $searchMiddle . "' not found"];
			return false;
		}
		$fullName = $middle['name'] ?? self::_qualifyName($searchMiddle, $provider);
		if (in_array($searchMiddle, $this->_configIgnoreMiddlewarelist, true) || in_array($fullName, $this->_configIgnoreMiddlewarelist, true)) {
			$this->_logMessage["middleware"][$searchMiddle] = ["result" => false, "message" => "middleware '" . $searchMiddle . "' in ignore list"];
			return false;
		}
		switch ($middle["type"] ?? '') {
			case "chain":
				if (!is_array($middle['chain']['middlewares'] ?? null)) {
					$this->_logMessage["middleware"][$searchMiddle] = ["result" => false, "message" => "middleware '" . $searchMiddle . "' in error"];
					return false;
				}
				foreach ($middle['chain']['middlewares'] as $middleware) {
					if (!$this->_searchMiddleware($middleware, $middle['provider'] ?? $provider)) {
						$this->_logMessage["middleware"][$searchMiddle] = ["result" => false, "message" => "middleware '" . $searchMiddle . "' stoped"];
						return false;
					}
				}
				break;
			case "ipallowlist":
			case "ipwhitelist":
				$ranges = $middle[$middle["type"] === "ipallowlist" ? 'ipAllowList' : 'ipWhiteList']['sourceRange'] ?? null;
				if (!is_array($ranges)) {
					$this->_logMessage["middleware"][$searchMiddle] = ["result" => false, "message" => "middleware '" . $searchMiddle . "' in error"];
					return false;
				}
				$allowed = false;
				foreach ($ranges as $range) {
					if ($this->_ipInRange($this->_clientIp, $range)) {
						$allowed = true;
						break;
					}
				}
				if (!$allowed) {
					$this->_logMessage["middleware"][$searchMiddle] = ["result" => false, "message" => "middleware '" . $searchMiddle . "' ip not match"];
					return false;
				}
				break;
			default:
				break;
		}
		$this->_logMessage["middleware"][$searchMiddle] = ["result" => true, "message" => "middleware '" . $searchMiddle . "' finish"];
		return true;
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
		if ($serviceName === '' || $depth > 3) {
			return '';
		}
		$service = $traefik->getService($this->_type, $serviceName);
		if ($service === null) {
			return '';
		}
		if (isset($service['loadBalancer'])) {
			$this->_passHostHeader = (bool) ($service['loadBalancer']['passHostHeader'] ?? true);
			if (!empty($service['serverStatus'])) {
				foreach ($service['serverStatus'] as $server => $status) {
					if ($status === 'UP') {
						return $this->_normalizeBackend((string) $server);
					}
				}
				return '';
			}
			$server = $service['loadBalancer']['servers'][0] ?? [];
			return $this->_normalizeBackend((string) ($server['url'] ?? $server['address'] ?? ''));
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

	public function buildLinkURL(array $entrypointsList, array $entrypointName): bool {
		// separe les conditon en prenant en compte les parenthèses et genere un tableau
		// exemple 1 : "(Host(`example.com`) && QueryRegexp(`mobile`, `^(true|yes)$`) && ClientIP(`192.168.1.0/24`)) || (Host(`example.com`) && Path(`/products`))"
		// resultat 1 : rule = [["Host(`example.com`)","and","QueryRegexp(`mobile`, `^(true|yes)$`)","and","ClientIP(`192.168.1.0/24`)"],"or",["Host(`example.com`)","and","Path(`/products`)"]]
		// exemple 2 : "(Host(`example.com`) && (QueryRegexp(`mobile`, `^(true|yes)$`) || QueryRegexp(`desktop`, `^(true|yes)$`)) && ClientIP(`192.168.1.0/24`)) || (Host(`example.com`) && Path(`/products`))"
		// resultat 2 : rule = [["Host(`example.com`)","and",["QueryRegexp(`mobile`, `^(true|yes)$`)","or","QueryRegexp(`desktop`, `^(true|yes)$`)"],"and","ClientIP(`192.168.1.0/24`)"],"or",["Host(`example.com`)","and","Path(`/products`)"]]
		$parsedRule = $this->_parseRule($this->_route['rule'] ?? '');
		// parcourir le tableau pour construire l'url
		if (!$this->_checkRules($parsedRule)) {
			return false;
		}
		$url = (isset($this->_route['tls']) ? 'https://' : 'http://');
		// si pas de host, on prend le nom de domaine de la session
		$url .= $this->_tempUrl['host'] ?? ($_SERVER['HTTP_HOST'] ?? 'localhost');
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
		if (isset($this->_tempUrl['path'])) {
			$url .= $this->_tempUrl['path'];
			$this->_internalUrlPath = $this->_tempUrl['path'];
		}
		if (isset($this->_tempUrl['query'])) {
			$url .= '?' . $this->_tempUrl['query'];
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
			switch ($middleware['type'] ?? '') {
				case 'stripprefix':
					foreach ($middleware['stripPrefix']['prefixes'] ?? [] as $prefix) {
						if (str_starts_with($path, rtrim($prefix, '/') . '/')) {
							return true;
						}
					}
					break;
				case 'stripprefixregex':
				case 'replacepath':
				case 'replacepathregex':
				case 'addprefix':
					return null;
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
