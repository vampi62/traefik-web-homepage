<?php
/**
 * Parsing of a Traefik router rule (v2 and v3 syntaxes) to build the link.
 *
 * Grammar (&& takes precedence over ||, as in Traefik):
 *   expr   := and ( '||' and )*
 *   and    := unary ( '&&' unary )*
 *   unary  := '!' unary | '(' expr ')' | Matcher '(' arguments ')'
 * Arguments are enclosed in `backquotes` or "double quotes".
 *
 * evaluate() returns the URL elements of the first satisfied alternative
 * (['host' => ?, 'path' => ?, 'query' => [...]]), or null if the rule cannot
 * match the client: ClientIP not concerned, Header / Method other than GET
 * (a browser click does not produce them), host not representable (non-literal regex).
 */
class TraefikRule {

	private string $_rule;
	private int $_pos = 0;
	private string $_clientIp;

	private function __construct(string $rule, string $clientIp) {
		$this->_rule = $rule;
		$this->_clientIp = $clientIp;
	}

	public static function evaluate(string $rule, string $clientIp): ?array {
		$parser = new self($rule, $clientIp);
		try {
			$tree = $parser->_parseOr();
			$parser->_skipSpaces();
			if ($parser->_pos < strlen($rule)) {
				throw new InvalidArgumentException('caractère inattendu en position ' . $parser->_pos);
			}
		} catch (InvalidArgumentException $e) {
			error_log('règle Traefik non comprise "' . $rule . '" : ' . $e->getMessage());
			return null;
		}
		return $parser->_eval($tree);
	}

	/* ---------- parsing ---------- */

	private function _parseOr(): array {
		$children = [$this->_parseAnd()];
		while ($this->_accept('||')) {
			$children[] = $this->_parseAnd();
		}
		return count($children) === 1 ? $children[0] : ['or', $children];
	}

	private function _parseAnd(): array {
		$children = [$this->_parseUnary()];
		while ($this->_accept('&&')) {
			$children[] = $this->_parseUnary();
		}
		return count($children) === 1 ? $children[0] : ['and', $children];
	}

	private function _parseUnary(): array {
		if ($this->_accept('!')) {
			return ['not', $this->_parseUnary()];
		}
		if ($this->_accept('(')) {
			$node = $this->_parseOr();
			if (!$this->_accept(')')) {
				throw new InvalidArgumentException('parenthèse fermante manquante');
			}
			return $node;
		}
		$this->_skipSpaces();
		if (!preg_match('/[A-Za-z][A-Za-z0-9]*/A', $this->_rule, $m, 0, $this->_pos)) {
			throw new InvalidArgumentException('matcher attendu en position ' . $this->_pos);
		}
		$this->_pos += strlen($m[0]);
		return ['matcher', $m[0], $this->_parseArguments()];
	}

	private function _parseArguments(): array {
		if (!$this->_accept('(')) {
			throw new InvalidArgumentException('"(" attendue en position ' . $this->_pos);
		}
		$args = [];
		while (true) {
			$this->_skipSpaces();
			$char = $this->_rule[$this->_pos] ?? '';
			if ($char === ')') {
				$this->_pos++;
				return $args;
			}
			if ($char === ',') {
				$this->_pos++;
			} elseif ($char === '`' && ($end = strpos($this->_rule, '`', $this->_pos + 1)) !== false) {
				$args[] = substr($this->_rule, $this->_pos + 1, $end - $this->_pos - 1);
				$this->_pos = $end + 1;
			} elseif ($char === '"' && preg_match('/"((?:[^"\\\\]|\\\\.)*)"/A', $this->_rule, $m, 0, $this->_pos)) {
				$args[] = stripcslashes($m[1]);
				$this->_pos += strlen($m[0]);
			} else {
				throw new InvalidArgumentException('argument invalide en position ' . $this->_pos);
			}
		}
	}

	private function _accept(string $token): bool {
		$this->_skipSpaces();
		if (substr($this->_rule, $this->_pos, strlen($token)) !== $token) {
			return false;
		}
		$this->_pos += strlen($token);
		return true;
	}

	private function _skipSpaces(): void {
		$this->_pos += strspn($this->_rule, " \t\r\n", $this->_pos);
	}

	/* ---------- evaluation ---------- */

	private function _eval(array $node): ?array {
		switch ($node[0]) {
			case 'or':
				// first satisfied alternative, preferring one that yields a host
				$fallback = null;
				foreach ($node[1] as $child) {
					$parts = $this->_eval($child);
					if ($parts !== null && isset($parts['host'])) {
						return $parts;
					}
					$fallback ??= $parts;
				}
				return $fallback;
			case 'and':
				$parts = [];
				foreach ($node[1] as $child) {
					$childParts = $this->_eval($child);
					if ($childParts === null) {
						return null;
					}
					$parts = self::_merge($parts, $childParts);
				}
				return $parts;
			case 'not':
				// only a condition on the client IP can be checked; any other negation
				// (e.g. !PathPrefix(`/api`)) does not change the link
				if ($node[1][0] === 'matcher' && strcasecmp($node[1][1], 'ClientIP') === 0) {
					return $this->_eval($node[1]) === null ? [] : null;
				}
				return [];
			default:
				return $this->_matcher($node[1], $node[2]);
		}
	}

	private function _matcher(string $name, array $args): ?array {
		$first = (string) ($args[0] ?? '');
		switch (strtolower($name)) {
			case 'host':
			case 'hostsni':
				if ($first === '*') {
					return []; // HostSNI(`*`): any host
				}
				return $first !== '' ? ['host' => $first] : null;
			case 'hostregexp':
			case 'hostsniregexp':
				$host = self::_regexLiteral($first);
				return $host !== null ? ['host' => $host] : null;
			case 'path':
			case 'pathprefix':
				// v2: templates "/api/{id:[0-9]+}" -> keep the fixed part
				if (str_contains($first, '{')) {
					$first = substr($first, 0, strrpos(substr($first, 0, strpos($first, '{')), '/') + 1);
				}
				return $first !== '' ? ['path' => $first] : [];
			case 'pathregexp':
				$path = self::_regexPrefix($first);
				return $path !== null && str_starts_with($path, '/') ? ['path' => $path] : [];
			case 'query':
				// v3: Query(`key`, `value`) or Query(`key`); v2: Query(`key=value`)
				if (count($args) >= 2) {
					return ['query' => [rawurlencode($first) . '=' . rawurlencode((string) $args[1])]];
				}
				return $first !== '' ? ['query' => [$first]] : [];
			case 'queryregexp':
				$value = self::_regexLiteral((string) ($args[1] ?? ''));
				return $value !== null ? ['query' => [rawurlencode($first) . '=' . rawurlencode($value)]] : [];
			case 'clientip':
				return Network::inList($this->_clientIp, $args) ? [] : null;
			case 'method':
				return in_array('GET', array_map('strtoupper', $args), true) ? [] : null;
			case 'alpn':
				return [];
			default: // Header, HeaderRegexp, Headers...: absent from a browser click
				return null;
		}
	}

	private static function _merge(array $parts, array $other): array {
		foreach (['host', 'path'] as $key) {
			if (!isset($parts[$key]) && isset($other[$key])) {
				$parts[$key] = $other[$key];
			}
		}
		if (!empty($other['query'])) {
			$parts['query'] = array_merge($parts['query'] ?? [], $other['query']);
		}
		return $parts;
	}

	/** Literal value of a simple regex ("^app\.example\.com$", "^(true|yes)$" -> "true"), otherwise null. */
	private static function _regexLiteral(string $regex): ?string {
		$regex = preg_replace('/^\^|\$$/', '', $regex);
		if (preg_match('/^\((?:\?:)?([^()]*)\)$/', $regex, $m)) {
			$regex = explode('|', $m[1])[0];
		}
		[$literal, $complete] = self::_literalPrefix($regex);
		return $complete && $literal !== '' ? $literal : null;
	}

	/** Fixed part of a path regex ("^/api/v[0-9]+" -> "/api/"). */
	private static function _regexPrefix(string $regex): ?string {
		[$literal, $complete] = self::_literalPrefix(preg_replace('/^\^|\$$/', '', $regex));
		if (!$complete) {
			$literal = substr($literal, 0, (int) strrpos($literal, '/') + 1);
		}
		return $literal !== '' ? $literal : null;
	}

	/** @return array{0:string, 1:bool} literal prefix, and true if the whole regex is literal */
	private static function _literalPrefix(string $regex): array {
		$literal = '';
		for ($i = 0, $length = strlen($regex); $i < $length; $i++) {
			$char = $regex[$i];
			if ($char === '\\' && isset($regex[$i + 1]) && !ctype_alnum($regex[$i + 1])) {
				$literal .= $regex[++$i]; // escaped metacharacter: "\." -> "."
			} elseif ($char === '\\' || strpbrk($char, '.[]{}()*+?|^$') !== false) {
				if (strpbrk($char, '*?{') !== false) {
					$literal = substr($literal, 0, -1); // the previous character is optional
				}
				return [$literal, false];
			} else {
				$literal .= $char;
			}
		}
		return [$literal, true];
	}
}
