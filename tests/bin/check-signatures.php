<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/**
 * Enforce typed signatures and PHPDoc in the plugin's own PHP files.
 *
 * Named functions and methods need a type on every parameter, a return
 * type, and a PHPDoc block with an @param line for each parameter and an
 * @return line. Closures and arrow functions need parameter and return
 * types (PHPDoc is optional for them).
 *
 * Usage: php tests/bin/check-signatures.php
 *
 * Exits 1 when a violation is found.
 */

$root  = dirname(__DIR__, 2);
$skip  = '#^(vendor|node_modules|assets|tests)/#';
$files = [];

$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

foreach ($iterator as $file) {
	$relative = substr($file->getPathname(), strlen($root) + 1);

	if ($file->getExtension() === 'php' && !preg_match($skip, $relative)) {
		$files[] = $relative;
	}
}

sort($files);

$problems = [];

foreach ($files as $relative) {
	foreach (signature_problems((string) file_get_contents($root . '/' . $relative)) as $problem) {
		$problems[] = $relative . ':' . $problem;
	}
}

if ($problems === []) {
	print 'Signatures and PHPDoc are complete in ' . count($files) . " files.\n";

	exit(0);
}

print "Untyped or undocumented functions:\n  " . implode("\n  ", $problems) . "\n";

exit(1);

/**
 * Signature and PHPDoc problems in one PHP source.
 *
 * @param string $source PHP source code.
 *
 * @return array<int,string> "line: message" entries.
 */
function signature_problems(string $source): array {
	$tokens   = token_get_all($source);
	$count    = count($tokens);
	$problems = [];

	for ($i = 0; $i < $count; $i++) {
		if (!is_array($tokens[$i]) || ($tokens[$i][0] !== T_FUNCTION && $tokens[$i][0] !== T_FN)) {
			continue;
		}

		$line = $tokens[$i][2];
		$j    = next_code($tokens, $i + 1);

		if ($j !== null && $tokens[$j] === '&') {
			$j = next_code($tokens, $j + 1);
		}

		$named = $j !== null && is_array($tokens[$j]) && $tokens[$j][0] === T_STRING;
		$name  = $named ? $tokens[$j][1] : ($tokens[$i][0] === T_FN ? 'fn' : 'closure');

		while ($j !== null && $j < $count && $tokens[$j] !== '(') {
			$j++;
		}

		if ($j === null || $j >= $count) {
			continue;
		}

		[$params, $close] = parse_params($tokens, $j);

		foreach ($params as [$type, $var]) {
			if ($type === '') {
				$problems[] = $line . ': ' . $name . '() parameter ' . $var . ' has no type';
			}
		}

		$k = next_code($tokens, $close + 1);

		if ($k !== null && is_array($tokens[$k]) && $tokens[$k][0] === T_USE) {
			$depth = 0;

			for ($k = $k + 1; $k < $count; $k++) {
				if ($tokens[$k] === '(') {
					$depth++;
				} elseif ($tokens[$k] === ')' && --$depth === 0) {
					break;
				}
			}

			$k = next_code($tokens, $k + 1);
		}

		if (($k === null || $tokens[$k] !== ':') && $name !== '__construct') {
			$problems[] = $line . ': ' . $name . '() has no return type';
		}

		if (!$named) {
			continue;
		}

		$doc = doc_comment($tokens, $i);

		if ($doc === null) {
			$problems[] = $line . ': ' . $name . '() has no PHPDoc block';

			continue;
		}

		foreach ($params as [, $var]) {
			if (!preg_match('/@param\s+\S+.*?\s&?(\.\.\.)?' . preg_quote($var, '/') . '\b/', $doc)) {
				$problems[] = $line . ': ' . $name . '() PHPDoc lacks @param for ' . $var;
			}
		}

		if (!preg_match('/@return\s+\S/', $doc) && $name !== '__construct') {
			$problems[] = $line . ': ' . $name . '() PHPDoc lacks @return';
		}
	}

	return $problems;
}

/**
 * Index of the next token that is not whitespace or a comment.
 *
 * @param array<int,mixed> $tokens Tokens.
 * @param int              $from   Start index.
 *
 * @return int|null
 */
function next_code(array $tokens, int $from): ?int {
	$count = count($tokens);

	for ($i = $from; $i < $count; $i++) {
		if (is_array($tokens[$i]) && in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
			continue;
		}

		return $i;
	}

	return null;
}

/**
 * Parameters of a declaration whose '(' is at $open.
 *
 * @param array<int,mixed> $tokens Tokens.
 * @param int              $open   Index of '('.
 *
 * @return array{0:array<int,array{0:string,1:string}>,1:int} [[type, $var], ...] and the index of ')'.
 */
function parse_params(array $tokens, int $open): array {
	$params = [];
	$depth  = 0;
	$type   = '';
	$count  = count($tokens);

	for ($i = $open; $i < $count; $i++) {
		$token = $tokens[$i];

		if ($token === '(' || $token === '[') {
			$depth++;

			continue;
		}

		if ($token === ')' || $token === ']') {
			$depth--;

			if ($depth === 0) {
				return [$params, $i];
			}

			continue;
		}

		if ($depth !== 1) {
			continue;
		}

		if ($token === ',') {
			$type = '';

			continue;
		}

		if ($type === '=') {
			continue;
		}

		if (!is_array($token)) {
			if ($token === '?' || (in_array($token, ['|', '&'], true) && $type !== '')) {
				$type .= $token;
			}

			continue;
		}

		if ($token[0] === T_VARIABLE) {
			$params[] = [$type, $token[1]];
			$type     = '=';

			continue;
		}

		if (in_array($token[0], [T_STRING, T_ARRAY, T_CALLABLE, T_STATIC, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
			$type .= $token[1];
		}
	}

	return [$params, $count - 1];
}

/**
 * PHPDoc comment directly above a declaration, skipping modifiers.
 *
 * @param array<int,mixed> $tokens Tokens.
 * @param int              $at     Index of the function keyword.
 *
 * @return string|null
 */
function doc_comment(array $tokens, int $at): ?string {
	$modifiers = [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_ABSTRACT, T_FINAL, T_WHITESPACE];

	for ($i = $at - 1; $i >= 0; $i--) {
		if (is_array($tokens[$i]) && in_array($tokens[$i][0], $modifiers, true)) {
			continue;
		}

		return (is_array($tokens[$i]) && $tokens[$i][0] === T_DOC_COMMENT) ? $tokens[$i][1] : null;
	}

	return null;
}
