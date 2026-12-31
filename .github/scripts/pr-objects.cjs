'use strict';

const { execFileSync } = require('node:child_process');
const { mkdtempSync, rmSync } = require('node:fs');
const { devNull, tmpdir } = require('node:os');
const { join, resolve } = require('node:path');

const sha = /^[0-9a-f]{40}$/;
const local = {
  PATH: process.env.PATH, GIT_CONFIG_NOSYSTEM: '1', GIT_CONFIG_GLOBAL: devNull,
  GIT_TERMINAL_PROMPT: '0', GIT_NO_LAZY_FETCH: '1', GIT_ALLOW_PROTOCOL: 'none',
  GIT_NO_REPLACE_OBJECTS: '1',
};

function git(cwd, args, { env = local, input, discard = false } = {}) {
  return execFileSync('git', args, {
    cwd, env, input, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024,
    stdio: ['pipe', discard ? 'ignore' : 'pipe', 'ignore'],
  });
}

// Read object IDs only. Paths are arbitrary bytes and never become arguments or patterns.
function comparisonBlobs(project, base) {
  const blobs = new Set();
  const add = (mode, id) => {
    if (mode !== '000000' && mode !== '160000') blobs.add(id);
  };
  const changes = git(project, [
    'diff', '--raw', '-z', '--no-abbrev', '--no-renames', '--no-ext-diff',
    '--no-textconv', '--ignore-submodules=none', '--diff-filter=ADT', base + '...HEAD', '--',
  ]).split('\0');
  // Git only compares similarity when there are both sources and destinations.
  const removed = [], added = [];
  for (let i = 0; i < changes.length - 1; i += 2) {
    const [before, after, oldId, newId] = changes[i].slice(1).split(' ');
    if (before !== '000000') removed.push([before, oldId]);
    if (after !== '000000') added.push([after, newId]);
  }
  if (removed.length && added.length) {
    for (const [mode, id] of [...removed, ...added]) add(mode, id);
  }

  // Maintenance reads the event base directly, even when the merge base is older.
  const notes = git(project, ['ls-tree', '-r', '-z', base, '--', '.changelog']);
  for (const record of notes.split('\0')) {
    if (!record) continue;
    const [mode, , id] = record.split('\t', 1)[0].split(' ');
    add(mode, id);
  }
  const metadata = git(project, ['ls-files', '--stage', '-z', '--', ':(glob)**/.gitattributes', '.gitmodules']);
  for (const record of metadata.split('\0')) {
    if (record) add(...record.split(' ', 2));
  }
  return [...blobs];
}

// A bare repository shares only the object store. Git 2.43 otherwise tries to
// contact the consumer's promisor remote even during a missing-object probe.
function hydrate(project, ids, url, token, core) {
  if (!ids.length) return;
  if (!ids.every(id => sha.test(id))) throw new Error('Invalid comparison object ID.');

  const cwd = mkdtempSync(join(tmpdir(), 'changelog-objects-'));
  try {
    git(cwd, ['init', '--bare', '--quiet']);
    const env = { ...local, GIT_OBJECT_DIRECTORY: join(project, '.git', 'objects') };
    const missing = () => {
      const types = git(cwd, ['cat-file', '--batch-check=%(objecttype)'], {
        env, input: ids.join('\n') + '\n',
      }).split('\n');
      return ids.filter((id, i) => types[i] !== 'blob');
    };
    const required = missing();
    if (!required.length) return;

    const auth = Buffer.from('x-access-token:' + token).toString('base64');
    core.setSecret(auth);
    git(cwd, ['-c', 'http.followRedirects=false', 'fetch', '--no-tags', '--no-write-fetch-head',
      '--no-recurse-submodules', '--filter=blob:none', '--stdin', url], {
      input: required.join('\n') + '\n', discard: true,
      env: {
        ...env, GIT_ALLOW_PROTOCOL: 'https',
        GIT_CONFIG_COUNT: '1', GIT_CONFIG_KEY_0: 'http.' + url + '.extraheader',
        GIT_CONFIG_VALUE_0: 'AUTHORIZATION: basic ' + auth,
      },
    });
    if (missing().length) throw new Error('Incomplete PR comparison objects.');
  } finally {
    rmSync(cwd, { recursive: true, force: true });
  }
}

function prepare({ context, core }) {
  const project = resolve('project');
  const { FF_HEAD: head, FF_BASE: base, FF_TOKEN: token } = process.env;
  const { owner, repo } = context.repo;
  const server = new URL(context.serverUrl);
  if (server.protocol !== 'https:' || !/^[\w.-]+$/.test(owner) || !/^[\w.-]+$/.test(repo)
      || !token || context.payload.pull_request?.head?.sha !== head
      || context.payload.pull_request?.base?.sha !== base) {
    throw new Error('Invalid PR checkout context.');
  }
  if (!sha.test(base) || !sha.test(head) || git(project, ['rev-parse', 'HEAD']).trim() !== head
      || git(project, ['rev-parse', '--is-shallow-repository']).trim() !== 'false') {
    throw new Error('Expected the exact PR head and complete Git history.');
  }

  hydrate(project, comparisonBlobs(project, base), server.origin + '/' + owner + '/' + repo, token, core);
  // Run the same rename-aware comparison as GitRepository with network access disabled.
  git(project, ['diff', '--no-ext-diff', '--no-textconv', '--relative', '--name-status',
    '-z', '--find-renames', base + '...HEAD', '--'], { discard: true });
}

module.exports = { prepare };
