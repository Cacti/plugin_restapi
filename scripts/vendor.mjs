/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
*/

/*
 * Copies the pinned RapiDoc build from node_modules into assets/rapidoc so
 * the documentation page works without a CDN. Run after changing the
 * version in package.json:
 *
 *   pnpm install && pnpm run vendor
 */

import { copyFileSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root   = join(dirname(fileURLToPath(import.meta.url)), '..');
const source = join(root, 'node_modules', 'rapidoc');
const target = join(root, 'assets', 'rapidoc');
const pkg    = JSON.parse(readFileSync(join(source, 'package.json'), 'utf8'));

mkdirSync(target, { recursive: true });

const files = [
	['dist/rapidoc-min.js', 'rapidoc-min.js'],
	['dist/rapidoc-min.js.LICENSE.txt', 'rapidoc-min.js.LICENSE.txt'],
	['LICENSE.txt', 'LICENSE.txt'],
];

for (const [from, to] of files) {
	copyFileSync(join(source, from), join(target, to));
	console.log(`copied ${from} -> assets/rapidoc/${to}`);
}

writeFileSync(join(target, 'VERSION'), `${pkg.name} ${pkg.version}\n`);
console.log(`vendored ${pkg.name} ${pkg.version}`);
