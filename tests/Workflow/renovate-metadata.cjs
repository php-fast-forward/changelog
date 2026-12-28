const assert = require('node:assert/strict');
const { test } = require('node:test');
const { collect, metadata } = require('../../.github/scripts/renovate-metadata.cjs');
const base = { target: '.agents/skills', sources: [{ from: 'github', package: 'php-fast-forward/.github', ref: 'v0.3.0', skills: ['fast-forward-dash-art'] }] };
const head = structuredClone(base);
head.sources[0].ref = 'v0.3.4';

test('extracts only immutable skill source reference updates', () => {
  assert.deepEqual(metadata(JSON.stringify(base), JSON.stringify(head)), ['php-fast-forward/.github']);
  for (const mutate of [x => x.target = 'other', x => x.sources[0].package = 'foreign/repo',
    x => x.sources[0].skills = ['other'], x => x.sources.push(x.sources[0]),
    x => delete x.sources[0].ref, x => x.sources[0].from = 'dir']) {
    const changed = structuredClone(head); mutate(changed);
    assert.throws(() => metadata(JSON.stringify(base), JSON.stringify(changed)));
  }
  assert.throws(() => metadata(JSON.stringify(base), JSON.stringify(base)));
  assert.throws(() => metadata('{', JSON.stringify(head)));
});

function fixture(options = {}) {
  Object.assign(process.env, { FF_PR_NUMBER: '140', FF_HEAD_SHA: 'a'.repeat(40), FF_REPOSITORY: 'owner/repo', FF_FRAGMENT_DIRECTORY: 'custom/notes' });
  const repository = { full_name: 'owner/repo', id: 1 };
  const pr = { number: 140, changed_files: options.files?.length || 2, state: 'open', user: { login: 'renovate[bot]', type: 'Bot', id: 29139614 },
    base: { sha: 'b'.repeat(40), ref: 'main', repo: repository }, head: { sha: 'a'.repeat(40), ref: 'renovate/skills', repo: repository } };
  const outputs = {};
  let reads = 0;
  const refs = [];
  const github = { rest: {
    users: { getByUsername: async () => ({ data: options.account || pr.user }) },
    pulls: { get: async () => { const snapshot = structuredClone(pr); if (++reads === 2 && options.race) snapshot.head.sha = 'c'.repeat(40); return { data: snapshot }; }, listFiles: () => {} },
    repos: { getContent: async ({ ref }) => { refs.push(ref); const bytes = Buffer.from(JSON.stringify(ref === pr.base.sha ? base : head)); if (options.invalidUtf8) bytes[bytes.indexOf('.agents') + 1] = 0xff; return { data: { type: 'file', encoding: 'base64', content: Buffer.from(bytes).toString('base64'), size: Buffer.byteLength(bytes) } }; } },
  }, paginate: async () => options.files || [{ filename: 'skills.json', status: 'modified' }, { filename: 'custom/notes/renovate-140.md', status: 'added' }] };
  const context = { repo: { owner: 'owner', repo: 'repo' }, eventName: 'pull_request_target', payload: { action: 'synchronize', pull_request: structuredClone(pr) } };
  if (options.mutate) options.mutate(pr, context);
  return { github, context, core: { setOutput: (name, value) => outputs[name] = value }, outputs, refs };
}

test('binds API contents to base/head and supports custom fragment path', async () => {
  const f = fixture(); await collect(f);
  assert.deepEqual(f.refs, ['b'.repeat(40), 'a'.repeat(40)]);
  assert.deepEqual(f.outputs, { 'dependency-names': 'php-fast-forward/.github', 'dependency-type': 'direct:development', 'package-ecosystem': 'github-skills' });
});

test('fails closed for identity, fork, closed, dispatch, unsupported files and races', async () => {
  for (const options of [
    { account: { login: 'renovate[bot]', type: 'Bot', id: 2 } },
    { mutate: pr => pr.user.type = 'User' },
    { mutate: pr => pr.head.repo = { id: 2, full_name: 'foreign/repo' } },
    { mutate: pr => pr.state = 'closed' },
    { mutate: (pr, context) => context.eventName = 'workflow_dispatch' },
    { race: true },
    { invalidUtf8: true },
    { files: [{ filename: 'composer.json', status: 'modified' }] },
    { files: [{ filename: 'skills.json', status: 'modified' }, { filename: '.changelog/renovate-140.md', status: 'added' }] },
  ]) {
    const f = fixture(options); await assert.rejects(collect(f)); assert.deepEqual(f.outputs, {});
  }
});

test('ignores arbitrary PR prose and labels', async () => {
  const f = fixture({ mutate: pr => { pr.body = 'security production foreign/package'; pr.labels = [{ name: 'major' }]; } });
  await collect(f); assert.equal(f.outputs['dependency-type'], 'direct:development');
});
