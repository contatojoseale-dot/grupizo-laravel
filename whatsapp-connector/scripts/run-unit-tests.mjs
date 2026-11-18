import { spawnSync } from 'node:child_process';
import { readdirSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const testsDir = join(root, 'tests');
const files = readdirSync(testsDir)
  .filter((name) => name.endsWith('.mjs'))
  .sort();

let failed = 0;
for (const file of files) {
  const result = spawnSync(process.execPath, [join(testsDir, file)], {
    cwd: root,
    stdio: 'pipe',
    encoding: 'utf8',
  });
  if (result.status === 0) {
    console.log(`ok    ${file}`);
  } else {
    failed++;
    console.error(`FAIL  ${file}`);
    if (result.stdout) console.error(result.stdout.trim());
    if (result.stderr) console.error(result.stderr.trim());
  }
}

console.log(`\n${files.length} connector unit tests, ${failed} failed`);
if (failed > 0) process.exit(1);
