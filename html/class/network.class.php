<?php
/**
 * Adresses IP : appartenance à une plage CIDR (IPv4 / IPv6) et IP réelle du client
 * derrière un ou plusieurs reverse proxies.
 */
class Network {

	// proxies de confiance par défaut : réseaux privés (Traefik, réseau Docker) et boucle locale
	const DEFAULT_TRUSTED_PROXIES = ['127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '::1/128', 'fc00::/7'];

	/**
	 * IP du client. X-Forwarded-For n'est lu que si la connexion vient d'un proxy de
	 * confiance, et il est parcouru de droite à gauche : la première adresse qui n'est
	 * pas un proxy de confiance est le client (une valeur forgée par le client, à
	 * gauche de la chaîne, est donc ignorée). Fonctionne aussi derrière mod_remoteip.
	 */
	public static function clientIp(array $trustedProxies): string {
		$ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
		if (!self::inList($ip, $trustedProxies) || empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
			return $ip;
		}
		$chain = array_map('trim', explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR']));
		for ($i = count($chain) - 1; $i >= 0; $i--) {
			if (@inet_pton($chain[$i]) === false) {
				break; // valeur invalide : on s'arrête au dernier maillon fiable
			}
			$ip = $chain[$i];
			if (!self::inList($ip, $trustedProxies)) {
				break;
			}
		}
		return $ip;
	}

	public static function inList(string $ip, array $ranges): bool {
		foreach ($ranges as $range) {
			if (self::inRange($ip, (string) $range)) {
				return true;
			}
		}
		return false;
	}

	// IPv4 et IPv6, avec ou sans masque CIDR
	public static function inRange(string $ip, string $range): bool {
		[$subnet, $bits] = array_pad(explode('/', trim($range), 2), 2, null);
		$ipBin = @inet_pton(trim($ip));
		$subnetBin = @inet_pton($subnet);
		if ($ipBin !== false && $subnetBin !== false && strlen($ipBin) === 16 && strlen($subnetBin) === 4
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
}
