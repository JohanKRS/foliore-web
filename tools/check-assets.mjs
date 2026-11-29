// Checks the browser code without a build step:
//   node tools/check-assets.mjs
// - every script under assets/js parses as an ES module;
// - every translation file is valid JSON with the same keys and placeholders as en.json;
// - every literal t('key') used in the scripts exists in en.json.

import { readFileSync, readdirSync, writeFileSync, mkdtempSync, rmSync } from 'node:fs';
import { join, relative } from 'node:path';
import { tmpdir } from 'node:os';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('..', import.meta.url));
const problems = [];

function filesIn(dir, extension) {
  return readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
    const path = join(dir, entry.name);
    if (entry.isDirectory()) return filesIn(path, extension);
    return path.endsWith(extension) ? [path] : [];
  });
}

const scripts = filesIn(join(root, 'assets/js'), '.js');
const scratch = mkdtempSync(join(tmpdir(), 'foliore-check-'));
try {
  for (const file of scripts) {
    const copy = join(scratch, 'module.mjs');
    writeFileSync(copy, readFileSync(file));
    const result = spawnSync(process.execPath, ['--check', copy], { encoding: 'utf8' });
    if (result.status !== 0) problems.push(`${relative(root, file)} does not parse:\n${result.stderr}`);
  }
} finally {
  rmSync(scratch, { recursive: true, force: true });
}

const i18nDir = join(root, 'assets/i18n');
const placeholders = (text) => [...text.matchAll(/\{(\w+)\}/g)].map((match) => match[1]).sort().join(',');
const english = JSON.parse(readFileSync(join(i18nDir, 'en.json'), 'utf8'));
const languages = JSON.parse(
  readFileSync(join(root, 'assets/js/i18n.js'), 'utf8')
    .match(/export const LANGUAGES = (\{[\s\S]*?\});/)[1]
    .replace(/'/g, '"')
    .replace(/(\w+):/g, '"$1":')
    .replace(/,\s*}/, '}'),
);

for (const code of Object.keys(languages)) {
  let strings;
  try {
    strings = JSON.parse(readFileSync(join(i18nDir, `${code}.json`), 'utf8'));
  } catch (error) {
    problems.push(`assets/i18n/${code}.json: ${error.message}`);
    continue;
  }
  for (const key of Object.keys(english)) {
    if (!(key in strings)) problems.push(`${code}.json is missing ${key}`);
    else if (placeholders(strings[key]) !== placeholders(english[key])) problems.push(`${code}.json ${key} has different placeholders`);
  }
  for (const key of Object.keys(strings)) {
    if (!(key in english)) problems.push(`${code}.json has ${key}, which en.json does not`);
  }
}

for (const file of scripts) {
  const source = readFileSync(file, 'utf8');
  for (const match of source.matchAll(/\bt\('([^'`$]+)'/g)) {
    const key = match[1];
    if (!(key in english) && !(`${key}.other` in english)) problems.push(`${relative(root, file)} uses missing key ${key}`);
  }
}

if (problems.length) {
  console.error(problems.join('\n'));
  process.exit(1);
}
console.log(`${scripts.length} scripts and ${Object.keys(languages).length} languages OK`);
