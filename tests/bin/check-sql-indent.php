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

/*
 * Cacti PSR for multi-line SQL: the verb (SELECT, UPDATE, ...) stays on the
 * first line with the call, and every following clause line is indented
 * at least one tab deeper than the line holding the statement, using tabs.
 *
 * Usage: php tests/bin/check-sql-indent.php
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
	foreach (sql_indent_problems((string) file_get_contents($root . '/' . $relative)) as $problem) {
		$problems[] = $relative . ':' . $problem;
	}
}

if ($problems === []) {
	print 'Multi-line SQL indentation is correct in ' . count($files) . " files.\n";

	exit(0);
}

print "Multi-line SQL clauses must be indented one tab deeper than the statement:\n  " . implode("\n  ", $problems) . "\n";

exit(1);

/**
 * Indentation problems of multi-line SQL strings in one PHP source.
 *
 * @param string $source PHP source code.
 *
 * @return array<int,string> "line: message" entries.
 */
function sql_indent_problems(string $source): array {
	$lines    = explode("\n", $source);
	$problems = [];

	foreach (sql_strings($source) as [$line, $text]) {
		if (!preg_match('/^\s*(SELECT|UPDATE|DELETE|INSERT|REPLACE)\b/i', $text) || strpos($text, "\n") === false) {
			continue;
		}

		$base = leading_tabs($lines[$line - 1] ?? '');
		$rows = explode("\n", $text);

		foreach (array_slice($rows, 1) as $offset => $row) {
			if (trim($row) === '' || preg_match('/^\s*[\'"]?\s*$/', $row)) {
				continue;
			}

			if (preg_match('/^ +/', $row)) {
				$problems[] = ($line + $offset + 1) . ': SQL clause indented with spaces';
			} elseif (leading_tabs($row) <= $base) {
				$problems[] = ($line + $offset + 1) . ': SQL clause not indented deeper than its statement';
			}
		}
	}

	return $problems;
}

/**
 * String literals with the line they start on. Double-quoted strings with
 * interpolation are joined into one text.
 *
 * @param string $source PHP source code.
 *
 * @return array<int,array{0:int,1:string}>
 */
function sql_strings(string $source): array {
	$out    = [];
	$tokens = token_get_all($source);
	$count  = count($tokens);
	$line   = 1;

	for ($i = 0; $i < $count; $i++) {
		$token = $tokens[$i];

		if (is_array($token)) {
			$line = $token[2];

			if ($token[0] === T_CONSTANT_ENCAPSED_STRING) {
				$out[] = [$line, substr($token[1], 1, -1)];
			}

			continue;
		}

		if ($token !== '"') {
			continue;
		}

		$start = $line;
		$text  = '';

		for ($i = $i + 1; $i < $count && $tokens[$i] !== '"'; $i++) {
			$text .= is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i];
		}

		$out[] = [$start, $text];
	}

	return $out;
}

/**
 * Number of leading tabs on a line.
 *
 * @param string $line Line of text.
 *
 * @return int
 */
function leading_tabs(string $line): int {
	return strlen($line) - strlen(ltrim($line, "\t"));
}
