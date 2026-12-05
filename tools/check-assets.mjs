// Checks the browser code without a build step:
//   node tools/check-assets.mjs
// - every script under assets/js parses as an ES module;
// - every translation file is valid JSON with the same keys and placeholders as en.json;
// - every literal t('key') used in the scripts exists in en.json;
// - every stylesheet under assets has its comments, strings and braces closed, and no */ without its /*
//   (a comment that lost its opening turns into the next rule's selector, and the browser drops the rule).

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

/** What is wrong with a stylesheet's comments, strings and braces, each with its line. */
function stylesheetProblems(css) {
  const found = [];
  const lineAt = (index) => css.slice(0, index).split('\n').length;
  const opened = [];
  for (let i = 0; i < css.length; i++) {
    const at = css[i];
    if (at === '/' && css[i + 1] === '*') {
      const end = css.indexOf('*/', i + 2);
      if (end < 0) {
        found.push(`line ${lineAt(i)}: a comment is never closed`);
        break;
      }
      const inner = css.indexOf('/*', i + 2);
      if (inner >= 0 && inner < end) found.push(`line ${lineAt(inner)}: /* inside a comment (is the */ before it missing?)`);
      i = end + 1;
    } else if (at === '*' && css[i + 1] === '/') {
      found.push(`line ${lineAt(i)}: */ without its /*`);
      i++;
    } else if (at === '"' || at === "'") {
      let j = i + 1;
      while (j < css.length && css[j] !== at && css[j] !== '\n') j += css[j] === '\\' ? 2 : 1;
      if (css[j] !== at) found.push(`line ${lineAt(i)}: a string is never closed`);
      i = j;
    } else if (at === '{') {
      opened.push(i);
    } else if (at === '}') {
      if (opened.length === 0) found.push(`line ${lineAt(i)}: } without its {`);
      else opened.pop();
    }
  }
  for (const index of opened) found.push(`line ${lineAt(index)}: { never closed`);
  return found;
}

const stylesheets = filesIn(join(root, 'assets'), '.css');
for (const file of stylesheets) {
  for (const problem of stylesheetProblems(readFileSync(file, 'utf8'))) problems.push(`${relative(root, file)} ${problem}`);
}

if (problems.length) {
  console.error(problems.join('\n'));
  process.exit(1);
}
console.log(`${scripts.length} scripts, ${stylesheets.length} stylesheet${stylesheets.length === 1 ? '' : 's'} and ${Object.keys(languages).length} languages OK`);
