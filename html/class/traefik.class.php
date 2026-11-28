<?php
/**
 * Client (lecture seule) de l'API Traefik.
 */
class Traefik {

	const TIMEOUT = 5;

	private array $_config;
	private string $_apiUrl;
	private array $_services = [];     // services préchargés, par type
	private string $_lastError = '';

	public function __construct(array $config) {
		$this->_config = $config;
		$this->_apiUrl = rtrim((string) ($config['apiUrl'] ?? ''), '/') . '/';
	}

	/** Hôte de Traefik déduit de apiUrl : sert à joindre ses entrypoints depuis ce conteneur. */
	public function getHost(): string {
		return (string) parse_url($this->_apiUrl, PHP_URL_HOST);
	}

	public function getLastError(): string {
		return $this->_lastError;
	}

	public function getRouterList(string $typeRouter): array {
		$exclude = $this->_config[$typeRouter]['exclude'] ?? [];
		$routers = [];
		foreach ($this->_list($typeRouter . '/routers') as $router) {
			if (in_array($router['provider'] ?? '', $exclude['provider'] ?? [], true)
				|| in_array($router['name'], $exclude['router'] ?? [], true)) {
				continue;
			}
			$routers[$router['name']] = $router;
		}
		return $routers;
	}

	public function getMiddlewareList(string $typeRouter): array {
		return array_column($this->_list($typeRouter . '/middlewares'), null, 'name');
	}

	public function getEntrypointList(): array {
		return array_column($this->_list('entrypoints'), null, 'name');
	}

	/** Charge tous les services d'un type en une requête (au lieu d'une requête par routeur). */
	public function preloadServices(string $typeRouter): void {
		$this->_services[$typeRouter] = array_column($this->_list($typeRouter . '/services'), null, 'name');
	}

	public function getService(string $typeRouter, string $serviceName): ?array {
		if (isset($this->_services[$typeRouter])) {
			return $this->_services[$typeRouter][$serviceName] ?? null;
		}
		return $this->_get($typeRouter . '/services/' . str_replace('%40', '@', rawurlencode($serviceName)));
	}

	/** Liste complète en suivant la pagination de l'API (en-tête X-Next-Page). */
	private function _list(string $path): array {
		$items = [];
		$page = 1;
		while (true) {
			$data = $this->_get($path . '?per_page=500&page=' . $page, $nextPage);
			if (!is_array($data)) {
				break;
			}
			foreach ($data as $item) {
				if (is_array($item) && isset($item['name'])) {
					$items[] = $item;
				}
			}
			if ($nextPage <= $page || $page >= 50) {
				break;
			}
			$page = $nextPage;
		}
		return $items;
	}

	private function _get(string $path, ?int &$nextPage = null): ?array {
		$nextPage = 0;
		$handle = curl_init($this->_apiUrl . $path);
		curl_setopt_array($handle, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECTTIMEOUT => self::TIMEOUT,
			CURLOPT_TIMEOUT => self::TIMEOUT,
			CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$nextPage): int {
				if (stripos($line, 'x-next-page:') === 0) {
					$nextPage = (int) trim(substr($line, 12));
				}
				return strlen($line);
			},
		]);
		$body = curl_exec($handle);
		$status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
		if ($body === false || $status === 0 || $status >= 500) {
			$this->_lastError = 'API Traefik injoignable';
			error_log('Traefik API ' . $this->_apiUrl . $path . ' : ' . ($body === false ? curl_error($handle) : 'HTTP ' . $status));
			return null;
		}
		if ($status !== 200) {
			return null; // 404 : routeur / service inconnu
		}
		$data = json_decode($body, true);
		return is_array($data) ? $data : null;
	}
}
