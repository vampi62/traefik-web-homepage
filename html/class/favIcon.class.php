<?php
/**
 * Recherche, téléchargement et mise en cache du favicon d'un routeur Traefik.
 *
 * Le lien affiché est construit à partir de la règle Traefik, mais le service
 * peut rediriger (https://wg.example.fr -> /login), être servi sous un préfixe,
 * vérifier l'en-tête Host, ne déclarer son icône que dans un manifest, etc.
 * La recherche procède donc ainsi :
 *
 *  1. Points de départ, dans l'ordre :
 *       a. le serveur backend (URL fournie par l'API Traefik), en envoyant les
 *          mêmes en-têtes que Traefik (Host public, X-Forwarded-*) : on évite
 *          ainsi les middlewares d'authentification et les restrictions d'IP ;
 *       b. l'URL publique (le lien de la page), jointe en passant par Traefik
 *          lui-même (CURLOPT_CONNECT_TO), exactement comme le navigateur.
 *  2. Les redirections sont suivies manuellement : HTTP 3xx, <meta refresh> et
 *     redirections JavaScript simples. Une redirection vers l'hôte public est
 *     ramenée sur le backend ; une redirection vers un autre domaine (portail
 *     SSO...) n'est pas suivie, pour ne pas récupérer l'icône du portail.
 *  3. Sur la page obtenue, les candidats sont essayés par ordre de préférence :
 *     <link rel="icon"> (SVG puis taille la plus adaptée), apple-touch-icon,
 *     icônes du manifest web, puis favicon.ico / .svg / .png. Une réponse n'est
 *     retenue que si son contenu est réellement une image (détection par
 *     signature : les SPA renvoient souvent leur index.html en 200).
 *  4. L'icône est enregistrée dans le dossier de cache (config "cacheDir", hors de
 *     la racine web) avec sa vraie extension, puis servie par icon.php. Si rien
 *     n'est trouvé, un marqueur évite de relancer la recherche à chaque affichage
 *     pendant MISS_TTL secondes (le bouton de rafraîchissement force la recherche).
 */
class FavIcon {

	const DEFAULT_CACHE_DIR = '/var/cache/webmenu';
	const IMAGE_TYPES = [
		'svg' => 'image/svg+xml', 'png' => 'image/png', 'ico' => 'image/x-icon', 'gif' => 'image/gif',
		'jpg' => 'image/jpeg', 'webp' => 'image/webp', 'avif' => 'image/avif', 'bmp' => 'image/bmp',
	];
	const MISS_TTL = 86400;            // délai avant de retenter un routeur sans favicon
	const TIME_BUDGET = 40;            // secondes max par routeur
	const MAX_REQUESTS = 40;           // requêtes HTTP max par routeur
	const MAX_REDIRECTS = 8;
	const MAX_PAGE_SIZE = 3145728;     // 3 Mo
	const MAX_ICON_SIZE = 2097152;     // 2 Mo
	const USER_AGENT = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';
	const ACCEPT_PAGE = 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';
	const ACCEPT_IMAGE = 'image/avif,image/webp,image/svg+xml,image/*,*/*;q=0.8';
	const ACCEPT_MANIFEST = 'application/manifest+json,application/json;q=0.9,*/*;q=0.8';

	private static string $_cacheDir = self::DEFAULT_CACHE_DIR . '/';

	private string $_routerName;
	private bool $_debug;
	private string $_publicUrl;
	private ?array $_public;           // URL publique (lien affiché) décomposée
	private ?array $_backend;          // URL du serveur backend décomposée
	private string $_pathPrefix;
	private ?bool $_stripPrefix;       // true : le préfixe est retiré avant le backend, null : inconnu
	private bool $_passHostHeader;
	private array $_connectTo = [];    // "hôte:port:traefik:port" pour joindre l'URL publique via Traefik
	private array $_tried = [];
	private int $_requests = 0;
	private float $_deadline;

	/**
	 * @param array  $target      voir Route::getFaviconTarget()
	 * @param string $routerName  nom complet du routeur (ex. "jeedom@docker"), sert de clé de cache
	 * @param string $traefikHost hôte de Traefik joignable depuis ce conteneur (déduit de apiUrl)
	 */
	public function __construct(array $target, string $routerName, string $traefikHost = '', bool $debug = false) {
		$this->_routerName = $routerName;
		$this->_debug = $debug;
		$this->_publicUrl = (string) ($target['publicUrl'] ?? '');
		$this->_public = self::_parse($this->_publicUrl);
		$this->_backend = self::_parse((string) ($target['backendUrl'] ?? ''));
		$this->_pathPrefix = (string) ($target['pathPrefix'] ?? '');
		$this->_stripPrefix = array_key_exists('stripPrefix', $target) ? $target['stripPrefix'] : false;
		$this->_passHostHeader = (bool) ($target['passHostHeader'] ?? true);
		if ($this->_public !== null && $traefikHost !== '' && !str_contains($this->_public['host'], ':')) {
			foreach ($target['entryPointPorts'] ?? [] as $publicPort => $traefikPort) {
				$this->_connectTo[] = $this->_public['host'] . ':' . $publicPort . ':' . $traefikHost . ':' . $traefikPort;
			}
		}
		$this->_deadline = microtime(true) + self::TIME_BUDGET;
	}

	/* ------------------------------------------------------------------ */
	/* Cache                                                              */
	/* ------------------------------------------------------------------ */

	public static function setCacheDir(string $dir): void {
		self::$_cacheDir = rtrim($dir, '/') . '/';
	}

	public static function getCacheDir(): string {
		return self::$_cacheDir;
	}

	/** Crée le dossier de cache si besoin et vérifie qu'il est accessible en écriture. */
	public static function isCacheWritable(): bool {
		$dir = rtrim(self::$_cacheDir, '/');
		return (is_dir($dir) || @mkdir($dir, 0755, true)) && is_writable($dir);
	}

	public static function cacheKey(string $routerName): string {
		return preg_replace('/[^A-Za-z0-9@._-]/', '_', $routerName);
	}

	/** Fichier en cache d'un routeur : ['file', 'ext', 'type', 'mtime', 'size'], ou null. */
	public static function findCached(string $routerName): ?array {
		$key = self::cacheKey($routerName);
		$best = null;
		foreach (self::IMAGE_TYPES as $ext => $type) {
			$file = self::$_cacheDir . $key . '-favicon.' . $ext;
			if (is_file($file) && ($size = filesize($file)) > 0 && ($best === null || filemtime($file) >= $best['mtime'])) {
				$best = ['file' => $file, 'ext' => $ext, 'type' => $type, 'mtime' => filemtime($file), 'size' => $size];
			}
		}
		return $best;
	}

	/** URL de l'icône en cache (avec ?v= pour invalider le cache navigateur), ou null. */
	public static function getCached(string $routerName): ?string {
		$cached = self::findCached($routerName);
		return $cached === null ? null : 'icon.php?n=' . rawurlencode($routerName) . '&v=' . $cached['mtime'];
	}

	/** Vrai si une recherche récente n'a rien donné (évite de la relancer à chaque affichage). */
	public static function hasRecentMiss(string $routerName): bool {
		$file = self::$_cacheDir . self::cacheKey($routerName) . '-favicon.miss';
		return is_file($file) && time() - filemtime($file) < self::MISS_TTL;
	}

	/* ------------------------------------------------------------------ */
	/* Recherche                                                          */
	/* ------------------------------------------------------------------ */

	/** Recherche l'icône, la met en cache et renvoie son chemin web (null si introuvable). */
	public function updateFavicon(): ?string {
		$reachable = false;
		foreach ($this->_startPoints() as [$startUrl, $viaBackend]) {
			$this->_log('point de départ : ' . $startUrl . ($viaBackend ? ' (backend)' : ' (public)'));
			$page = $this->_loadPage($startUrl, $viaBackend);
			if ($page === null) {
				continue;
			}
			$reachable = $reachable || $page['status'] < 500;
			$icon = $this->_findIcon($page, $startUrl, $viaBackend);
			if ($icon !== null) {
				$this->_log('favicon retenu : ' . $icon['url'] . ' (' . $icon['ext'] . ')');
				return $this->_store($icon);
			}
		}
		$this->_log('aucun favicon trouvé');
		if ($reachable) {
			@touch(self::$_cacheDir . self::cacheKey($this->_routerName) . '-favicon.miss');
		}
		return null;
	}

	/** Liste ordonnée des URL de départ : [url, viaBackend]. */
	private function _startPoints(): array {
		$points = [];
		if ($this->_backend !== null) {
			$origin = self::_origin($this->_backend);
			// le backend reçoit le préfixe sauf si un middleware stripPrefix le retire
			if ($this->_pathPrefix !== '' && $this->_stripPrefix !== true) {
				$points[] = [$origin . '/' . ltrim($this->_pathPrefix, '/'), true];
			}
			$points[] = [$origin . '/', true];
		}
		if ($this->_public !== null) {
			$points[] = [$this->_publicUrl, false];
		}
		return $points;
	}

	/**
	 * Charge la page HTML finale à partir d'une URL en suivant les redirections.
	 * Renvoie null si le point de départ est injoignable.
	 */
	private function _loadPage(string $url, bool $viaBackend): ?array {
		$visited = [];
		$previous = null;
		$lastStatus = 0;
		for ($hop = 0; $hop <= self::MAX_REDIRECTS && !isset($visited[$url]); $hop++) {
			$visited[$url] = true;
			$response = $this->_request($url, self::ACCEPT_PAGE, self::MAX_PAGE_SIZE);
			if ($response['status'] === 0) {
				// injoignable : abandon au départ, sinon on garde l'origine de la dernière réponse
				return $previous === null ? null : self::_emptyPage($previous, $lastStatus);
			}
			$previous = $url;
			$lastStatus = $response['status'];
			if ($response['status'] >= 300 && $response['status'] < 400) {
				$next = $response['location'] !== null ? $this->_followTarget($response['location'], $viaBackend) : null;
				if ($next === null) {
					// redirection vers un autre domaine (SSO...) : on reste sur l'origine du service
					$this->_log('redirection non suivie : ' . ($response['location'] ?? '(vide)'));
					return self::_emptyPage($url, $response['status']);
				}
				$url = $next;
				continue;
			}
			$page = $this->_parseHtml(self::_isHtml($response) ? $response['body'] : '', $url);
			$page['status'] = $response['status'];
			// redirection côté client, uniquement si la page ne déclare aucune icône
			if (!$page['icons'] && $page['manifest'] === null && $page['redirect'] !== null) {
				$next = $this->_followTarget($page['redirect'], $viaBackend);
				if ($next !== null) {
					$this->_log('redirection côté client : ' . $page['redirect']);
					$url = $next;
					continue;
				}
			}
			return $page;
		}
		return self::_emptyPage($url, $lastStatus);
	}

	/** Essaie les candidats de la page par ordre de préférence. */
	private function _findIcon(array $page, string $startUrl, bool $viaBackend): ?array {
		$groups = [
			fn () => $page['icons'],
			fn () => $page['manifest'] !== null ? $this->_manifestIcons($page['manifest'], $viaBackend) : [],
			fn () => $this->_fallbacks($page['url'], $startUrl),
		];
		foreach ($groups as $group) {
			foreach ($group() as $candidate) {
				if ($this->_outOfBudget()) {
					return null;
				}
				$icon = $this->_fetchIcon($candidate['url'], $viaBackend);
				if ($icon !== null) {
					return $icon;
				}
			}
		}
		return null;
	}

	/** Extrait icônes, manifest et redirection éventuelle d'une page HTML. */
	private function _parseHtml(string $html, string $pageUrl): array {
		$page = ['url' => $pageUrl, 'status' => 0, 'icons' => [], 'manifest' => null, 'redirect' => null];
		if (trim($html) === '') {
			return $page;
		}
		$base = $pageUrl;
		$doc = self::_dom($html);
		if ($doc !== null) {
			foreach ($doc->getElementsByTagName('base') as $node) {
				$href = self::_attr($node, 'href');
				if ($href !== '') {
					$base = self::_resolve($pageUrl, $href) ?? $pageUrl;
					break;
				}
			}
			foreach ($doc->getElementsByTagName('link') as $node) {
				$rels = preg_split('/\s+/', strtolower(self::_attr($node, 'rel')), -1, PREG_SPLIT_NO_EMPTY);
				$url = self::_resolve($base, self::_attr($node, 'href'));
				if (!$rels || $url === null) {
					continue;
				}
				if (in_array('manifest', $rels, true)) {
					$page['manifest'] ??= $url;
				} elseif (in_array('icon', $rels, true)) { // "icon", "shortcut icon"
					$page['icons'][] = ['url' => $url, 'score' => self::_score(self::_attr($node, 'sizes'), self::_attr($node, 'type'), $url)];
				} elseif (array_intersect(['apple-touch-icon', 'apple-touch-icon-precomposed'], $rels)) {
					$page['icons'][] = ['url' => $url, 'score' => 70];
				}
				// "mask-icon" volontairement ignoré : SVG monochrome, souvent invisible
			}
			foreach ($doc->getElementsByTagName('meta') as $node) {
				if (strtolower(self::_attr($node, 'http-equiv')) === 'refresh'
					&& preg_match('/url\s*=\s*([\'"]?)([^\'"]+)\1/i', self::_attr($node, 'content'), $m)) {
					$page['redirect'] = self::_resolve($base, $m[2]);
					break;
				}
			}
		}
		if ($page['redirect'] === null && preg_match(
			'/(?<![\w$.])(?:(?:window|document|top|self)\.)?location(?:\.href)?\s*=\s*([\'"])([^\'"]+)\1|(?<![\w$])location\.(?:replace|assign)\(\s*([\'"])([^\'"]+)\3\s*\)/i',
			$html, $m)) {
			$page['redirect'] = self::_resolve($base, ($m[2] ?? '') !== '' ? $m[2] : ($m[4] ?? ''));
		}
		$page['icons'] = self::_sortCandidates($page['icons']);
		return $page;
	}

	/** Icônes déclarées dans le manifest web (PWA). */
	private function _manifestIcons(string $manifestUrl, bool $viaBackend): array {
		$response = $this->_request($this->_iconTarget($manifestUrl, $viaBackend), self::ACCEPT_MANIFEST, self::MAX_PAGE_SIZE);
		if ($response['status'] !== 200) {
			return [];
		}
		$manifest = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $response['body']), true);
		if (!is_array($manifest) || !is_array($manifest['icons'] ?? null)) {
			return [];
		}
		$icons = [];
		foreach ($manifest['icons'] as $icon) {
			if (!is_array($icon) || !is_string($icon['src'] ?? null) || ($url = self::_resolve($manifestUrl, $icon['src'])) === null) {
				continue;
			}
			$purposes = preg_split('/\s+/', strtolower(trim((string) ($icon['purpose'] ?? 'any'))), -1, PREG_SPLIT_NO_EMPTY) ?: ['any'];
			if (in_array('any', $purposes, true)) {
				$score = self::_score((string) ($icon['sizes'] ?? ''), (string) ($icon['type'] ?? ''), $url) - 15;
			} elseif (in_array('maskable', $purposes, true)) {
				$score = 45; // marges importantes, mais mieux que rien
			} else {
				continue;   // monochrome
			}
			$icons[] = ['url' => $url, 'score' => $score];
		}
		return self::_sortCandidates($icons);
	}

	/** Emplacements conventionnels : dossier de la page, préfixe de départ, racine. */
	private function _fallbacks(string $pageUrl, string $startUrl): array {
		$dirs = [];
		$origins = [];
		foreach ([$pageUrl => false, $startUrl => true] as $url => $isPrefix) {
			$p = self::_parse($url);
			if ($p === null) {
				continue;
			}
			$path = $p['path'] ?? '/';
			$dir = $isPrefix ? rtrim($path, '/') . '/' : substr($path, 0, strrpos($path, '/') + 1);
			$origin = self::_origin($p);
			$dirs[] = $origin . ($dir === '' ? '/' : $dir);
			$dirs[] = $origin . '/';
			$origins[] = $origin;
		}
		$candidates = [];
		foreach (array_unique($dirs) as $dir) {
			foreach (['favicon.ico', 'favicon.svg', 'favicon.png'] as $file) {
				$candidates[] = ['url' => $dir . $file, 'score' => 0];
			}
		}
		foreach (array_unique($origins) as $origin) {
			$candidates[] = ['url' => $origin . '/apple-touch-icon.png', 'score' => 0];
		}
		return $candidates;
	}

	/** Télécharge un candidat et vérifie qu'il s'agit bien d'une image. */
	private function _fetchIcon(string $url, bool $viaBackend): ?array {
		if (str_starts_with(strtolower($url), 'data:')) {
			return self::_decodeDataUri($url);
		}
		$target = $this->_iconTarget($url, $viaBackend);
		for ($hop = 0; $hop < 4; $hop++) {
			if (isset($this->_tried[$target])) {
				return null;
			}
			$this->_tried[$target] = true;
			$response = $this->_request($target, self::ACCEPT_IMAGE, self::MAX_ICON_SIZE);
			if ($response['status'] >= 300 && $response['status'] < 400 && $response['location'] !== null) {
				$target = $this->_iconTarget($response['location'], $viaBackend);
				continue;
			}
			if ($response['status'] < 200 || $response['status'] >= 300) {
				return null;
			}
			$ext = self::_sniff($response['body']);
			return $ext === null ? null : ['url' => $target, 'ext' => $ext, 'data' => $response['body']];
		}
		return null;
	}

	private function _store(array $icon): ?string {
		$key = self::cacheKey($this->_routerName);
		$file = self::$_cacheDir . $key . '-favicon.' . $icon['ext'];
		$tmp = $file . '.' . getmypid() . '.tmp';
		if (@file_put_contents($tmp, $icon['data']) === false || !@rename($tmp, $file)) {
			@unlink($tmp);
			error_log('[favicon ' . $this->_routerName . '] écriture impossible dans ' . self::$_cacheDir);
			return null;
		}
		// une seule icône par routeur : on supprime les anciennes extensions et le marqueur d'échec
		foreach (array_keys(self::IMAGE_TYPES) as $ext) {
			if ($ext !== $icon['ext']) {
				@unlink(self::$_cacheDir . $key . '-favicon.' . $ext);
			}
		}
		@unlink(self::$_cacheDir . $key . '-favicon.miss');
		clearstatcache();
		return self::getCached($this->_routerName);
	}

	/* ------------------------------------------------------------------ */
	/* HTTP                                                               */
	/* ------------------------------------------------------------------ */

	/** @return array{status:int, type:string, body:string, location:?string} */
	private function _request(string $url, string $accept, int $maxSize): array {
		$empty = ['status' => 0, 'type' => '', 'body' => '', 'location' => null];
		$p = self::_parse($url);
		if ($p === null || !in_array($p['scheme'], ['http', 'https'], true) || $this->_outOfBudget()) {
			return $empty;
		}
		$this->_requests++;
		$headers = ['Accept: ' . $accept, 'Accept-Language: fr-FR,fr;q=0.9,en;q=0.8'];
		$connectTo = [];
		if ($this->_backend !== null && $p['host'] === $this->_backend['host']) {
			// requête directe au backend : on envoie ce que Traefik enverrait
			if ($this->_public !== null && $this->_passHostHeader) {
				$host = self::_hostHeader($this->_public);
				$headers[] = 'Host: ' . $host;
				$headers[] = 'X-Forwarded-Host: ' . $host;
				$headers[] = 'X-Forwarded-Proto: ' . $this->_public['scheme'];
				$headers[] = 'X-Forwarded-Port: ' . $this->_public['port'];
				if ($this->_stripPrefix === true && $this->_pathPrefix !== '') {
					$headers[] = 'X-Forwarded-Prefix: ' . rtrim($this->_pathPrefix, '/');
				}
			}
		} elseif ($this->_public !== null && $p['host'] === $this->_public['host']) {
			$connectTo = $this->_connectTo;
		}
		[$response, $errno, $error] = $this->_exec($url, $headers, $connectTo, $maxSize);
		if ($connectTo && in_array($errno, [CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT], true)) {
			// Traefik injoignable sous ce nom : on retente avec la résolution DNS normale
			[$response, $errno, $error] = $this->_exec($url, $headers, [], $maxSize);
		}
		$this->_log(sprintf('%s -> %d %s%s%s', $url, $response['status'], $response['type'],
			$response['location'] !== null ? ' => ' . $response['location'] : '', $errno ? ' [' . $error . ']' : ''));
		return $response;
	}

	private function _exec(string $url, array $headers, array $connectTo, int $maxSize): array {
		$body = '';
		$options = [
			CURLOPT_FOLLOWLOCATION => false, // redirections gérées à la main (voir _followTarget)
			CURLOPT_SSL_VERIFYPEER => false,
			CURLOPT_SSL_VERIFYHOST => 0,
			CURLOPT_CONNECTTIMEOUT => 4,
			CURLOPT_TIMEOUT => 10,
			CURLOPT_ENCODING => '',
			CURLOPT_USERAGENT => self::USER_AGENT,
			CURLOPT_HTTPHEADER => $headers,
			CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, $maxSize): int {
				$body .= $chunk;
				return strlen($body) > $maxSize ? 0 : strlen($chunk); // 0 = interrompt le transfert
			},
		];
		if (defined('CURLOPT_PROTOCOLS_STR')) {
			$options[CURLOPT_PROTOCOLS_STR] = 'http,https';
		} else {
			$options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
		}
		if ($connectTo) {
			$options[CURLOPT_CONNECT_TO] = $connectTo;
		}
		$handle = curl_init($url);
		curl_setopt_array($handle, $options);
		$ok = curl_exec($handle) !== false;
		$redirect = curl_getinfo($handle, CURLINFO_REDIRECT_URL);
		return [[
			'status' => $ok ? (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE) : 0,
			'type' => strtolower((string) curl_getinfo($handle, CURLINFO_CONTENT_TYPE)),
			'body' => $ok ? $body : '',
			'location' => is_string($redirect) && $redirect !== '' ? $redirect : null,
		], curl_errno($handle), curl_error($handle)];
	}

	private function _outOfBudget(): bool {
		return $this->_requests >= self::MAX_REQUESTS || microtime(true) > $this->_deadline;
	}

	/* ------------------------------------------------------------------ */
	/* URL                                                                */
	/* ------------------------------------------------------------------ */

	/** Prochaine URL à charger pour une redirection de page, ou null si elle sort du service. */
	private function _followTarget(string $url, bool $viaBackend): ?string {
		$p = self::_parse($url);
		if ($p === null || !in_array($p['scheme'], ['http', 'https'], true)) {
			return null;
		}
		if ($viaBackend) {
			return $this->_toBackend($url);
		}
		return $this->_public !== null && $p['host'] === $this->_public['host'] ? $url : null;
	}

	/** URL à télécharger pour une icône (une icône sur un CDN externe reste autorisée). */
	private function _iconTarget(string $url, bool $viaBackend): string {
		return $viaBackend ? ($this->_toBackend($url) ?? $url) : $url;
	}

	/**
	 * Ramène une URL sur le backend : une URL de l'hôte public est réécrite vers le
	 * backend (en retirant le préfixe si Traefik le retire). Null pour un autre hôte.
	 */
	private function _toBackend(string $url): ?string {
		$p = self::_parse($url);
		if ($p === null || $this->_backend === null) {
			return null;
		}
		if ($p['host'] === $this->_backend['host']) {
			return $url;
		}
		if ($this->_public === null || $p['host'] !== $this->_public['host']) {
			return null;
		}
		$path = $p['path'] ?? '/';
		$prefix = rtrim($this->_pathPrefix, '/');
		if ($this->_stripPrefix === true && $prefix !== '' && ($path === $prefix || str_starts_with($path, $prefix . '/'))) {
			$path = substr($path, strlen($prefix)) ?: '/';
		}
		return self::_origin($this->_backend) . $path . (isset($p['query']) ? '?' . $p['query'] : '');
	}

	private static function _parse(string $url): ?array {
		$p = $url === '' ? false : parse_url($url);
		if (!is_array($p) || empty($p['host']) || empty($p['scheme'])) {
			return null;
		}
		$p['scheme'] = strtolower($p['scheme']);
		$p['host'] = strtolower($p['host']);
		$p['port'] = (int) ($p['port'] ?? ($p['scheme'] === 'https' ? 443 : 80));
		return $p;
	}

	private static function _hostHeader(array $p): string {
		$default = $p['scheme'] === 'https' ? 443 : 80;
		return $p['host'] . ($p['port'] !== $default ? ':' . $p['port'] : '');
	}

	private static function _origin(array $p): string {
		return $p['scheme'] . '://' . self::_hostHeader($p);
	}

	/** Résolution d'une référence relative (RFC 3986), limitée à http(s) et data:. */
	private static function _resolve(string $base, string $ref): ?string {
		$ref = trim($ref);
		if ($ref === '' || str_starts_with($ref, '#')) {
			return null;
		}
		if (preg_match('/^([a-z][a-z0-9+.-]*):/i', $ref, $m)) {
			return in_array(strtolower($m[1]), ['http', 'https', 'data'], true) ? $ref : null;
		}
		$b = self::_parse($base);
		if ($b === null) {
			return null;
		}
		if (str_starts_with($ref, '//')) {
			return $b['scheme'] . ':' . $ref;
		}
		$ref = explode('#', $ref, 2)[0];
		$origin = self::_origin($b);
		$basePath = $b['path'] ?? '/';
		if (str_starts_with($ref, '?')) {
			return $origin . $basePath . $ref;
		}
		[$path, $query] = array_pad(explode('?', $ref, 2), 2, null);
		if (!str_starts_with($path, '/')) {
			$path = substr($basePath, 0, strrpos($basePath, '/') + 1) . $path;
		}
		return $origin . self::_removeDotSegments($path) . ($query !== null ? '?' . $query : '');
	}

	private static function _removeDotSegments(string $path): string {
		$out = [];
		foreach (explode('/', $path) as $segment) {
			if ($segment === '..') {
				if (count($out) > 1) {
					array_pop($out);
				}
			} elseif ($segment !== '.') {
				$out[] = $segment;
			}
		}
		if (str_ends_with($path, '/.') || str_ends_with($path, '/..')) {
			$out[] = '';
		}
		$result = implode('/', $out);
		return str_starts_with($result, '/') ? $result : '/' . $result;
	}

	/* ------------------------------------------------------------------ */
	/* Contenu                                                            */
	/* ------------------------------------------------------------------ */

	/** Score d'un candidat : SVG > PNG 48-256 px > icône sans taille > petites icônes. */
	private static function _score(string $sizes, string $type, string $url): int {
		$sizes = strtolower(trim($sizes));
		$path = strtolower((string) parse_url($url, PHP_URL_PATH));
		if (str_contains(strtolower($type), 'svg') || str_ends_with($path, '.svg')
			|| str_starts_with(strtolower($url), 'data:image/svg') || $sizes === 'any') {
			return 100;
		}
		$size = preg_match_all('/(\d+)x\d+/', $sizes, $m) ? max(array_map('intval', $m[1])) : 0;
		if ($size === 0) {
			return 80;
		}
		if ($size >= 48) {
			return 95 - min(10, intdiv(abs($size - 128), 32));
		}
		return $size >= 32 ? 85 : 60;
	}

	private static function _sortCandidates(array $candidates): array {
		usort($candidates, fn ($a, $b) => $b['score'] <=> $a['score']); // tri stable : l'ordre du document départage
		return $candidates;
	}

	/** Type d'image d'après la signature du contenu (indépendant du Content-Type annoncé). */
	private static function _sniff(string $data): ?string {
		if (strlen($data) < 4) {
			return null;
		}
		foreach (["\x89PNG\r\n\x1a\n" => 'png', "\x00\x00\x01\x00" => 'ico', "\x00\x00\x02\x00" => 'ico',
			'GIF87a' => 'gif', 'GIF89a' => 'gif', "\xFF\xD8\xFF" => 'jpg'] as $magic => $ext) {
			if (str_starts_with($data, (string) $magic)) {
				return $ext;
			}
		}
		if (str_starts_with($data, 'RIFF') && substr($data, 8, 4) === 'WEBP') {
			return 'webp';
		}
		if (substr($data, 4, 4) === 'ftyp' && in_array(substr($data, 8, 4), ['avif', 'avis'], true)) {
			return 'avif';
		}
		if (str_starts_with($data, 'BM') && strlen($data) > 26 && unpack('V', substr($data, 2, 4))[1] === strlen($data)) {
			return 'bmp';
		}
		$head = strtolower(substr(ltrim(preg_replace('/^\xEF\xBB\xBF/', '', substr($data, 0, 4096))), 0, 4096));
		if (str_contains($head, '<svg') && !str_contains($head, '<html')) {
			return 'svg';
		}
		return null;
	}

	private static function _decodeDataUri(string $uri): ?array {
		if (!preg_match('/^data:([^,]*),(.*)$/is', $uri, $m)) {
			return null;
		}
		$data = str_ends_with(strtolower($m[1]), ';base64') ? base64_decode(preg_replace('/\s+/', '', $m[2]), true) : rawurldecode($m[2]);
		if (!is_string($data) || $data === '' || strlen($data) > self::MAX_ICON_SIZE || ($ext = self::_sniff($data)) === null) {
			return null;
		}
		return ['url' => 'data:' . $m[1], 'ext' => $ext, 'data' => $data];
	}

	private static function _isHtml(array $response): bool {
		return str_contains($response['type'], 'html')
			|| ($response['type'] === '' && preg_match('/^\s*</', $response['body']) === 1);
	}

	private static function _emptyPage(string $url, int $status): array {
		return ['url' => $url, 'status' => $status, 'icons' => [], 'manifest' => null, 'redirect' => null];
	}

	/** Parseur HTML5 natif (PHP >= 8.4) si disponible, sinon DOMDocument. */
	private static function _dom(string $html): ?object {
		if (class_exists('Dom\HTMLDocument')) {
			try {
				return @\Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
			} catch (\Throwable) {
			}
		}
		$doc = new DOMDocument();
		$previous = libxml_use_internal_errors(true);
		$loaded = $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NONET);
		libxml_clear_errors();
		libxml_use_internal_errors($previous);
		return $loaded ? $doc : null;
	}

	private static function _attr(object $node, string $name): string {
		return trim((string) $node->getAttribute($name));
	}

	private function _log(string $message): void {
		if ($this->_debug) {
			error_log('[favicon ' . $this->_routerName . '] ' . $message);
		}
	}
}
