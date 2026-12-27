const assert = require('node:assert/strict');
const { test } = require('node:test');
const { checkoutPaths } = require('../../.github/scripts/pr-checkout.cjs');

const base = 'a'.repeat(40);
const head = 'b'.repeat(40);
const patterns = '/.changelog\n/CHANGELOG.md';

function fixture(overrides = {}, files = [{ filename: '.changelog/fix.md', status: 'added' }]) {
  const env = {
    FF_OPERATION: 'check', FF_FRAGMENT_DIRECTORY: '.changelog', FF_CHANGELOG_FILE: 'CHANGELOG.md',
    FF_REPOSITORY: 'example/consumer', FF_GENERATED_FILES: '[]', FF_BASE: base, FF_HEAD: head,
    FF_MANAGED_BRANCH: 'changelog/version', ...overrides,
  };
  const context = { repo: { owner: 'example', repo: 'consumer' }, payload: { pull_request: { head: { ref: 'fix' } } } };
  const requests = [];
  const github = { rest: { repos: { compareCommitsWithBasehead: async request => {
    requests.push(request);
    return { data: { merge_base_commit: { sha: base }, files } };
  } } } };
  return { github, context, env, requests };
}

test('checks and feedback keep only constant paths after the exact comparison', async () => {
  for (const operation of ['check', 'pr-status']) {
    const input = fixture({ FF_OPERATION: operation }, [
      { filename: '.changelog/note.md', status: 'added' }, { filename: 'src/file', status: 'modified' },
      { filename: '.changelog/AGENTS.md', status: 'modified' },
    ]);
    assert.equal(await checkoutPaths(input), patterns);
    assert.deepEqual(input.requests, [{ owner: 'example', repo: 'consumer', basehead: `${base}...${head}`, page: 1, per_page: 1 }]);
  }
});

test('custom paths, other repositories and generated output preserve full checkout', async () => {
  for (const overrides of [
    { FF_FRAGMENT_DIRECTORY: 'lib/.changelog' }, { FF_CHANGELOG_FILE: 'changelog.md' },
    { FF_CHANGELOG_FILE: 'CHANGELOG.md\n/*' }, { FF_GENERATED_FILES: '["dist/tool"]' },
    { FF_BASE: '' }, { FF_REPOSITORY: 'other/repo' }, { FF_MANAGED_BRANCH: 'fix' },
  ]) {
    const input = fixture(overrides);
    assert.equal(await checkoutPaths(input), '');
    assert.deepEqual(input.requests, []);
  }
});

test('uncertain or historical comparisons keep all blobs', async () => {
  for (const files of [
    [], null, Array(300).fill({ filename: 'part', status: 'added' }),
    [{ filename: 'unrelated', status: 'removed' }], [{ filename: 'other', status: 'renamed', previous_filename: 'old' }],
    [{ filename: '.changelog/nested/AGENTS.md', status: 'modified' }],
    [{ filename: '.changelog/old.md', status: 'modified' }], [{ filename: 'CHANGELOG.md', status: 'modified' }],
  ]) assert.equal(await checkoutPaths(fixture({}, files)), '');
  const input = fixture();
  input.github.rest.repos.compareCommitsWithBasehead = async () => { throw new Error('unavailable'); };
  assert.equal(await checkoutPaths(input), '');
  assert.equal(await checkoutPaths(fixture({ FF_BASE: 'c'.repeat(40) })), '');
});

test('Dependabot only needs the base and never compares the live PR', async () => {
  const input = fixture({ FF_OPERATION: 'dependabot', FF_HEAD: '', FF_BASE: '' });
  assert.equal(await checkoutPaths(input), patterns);
  assert.deepEqual(input.requests, []);
  input.env.FF_FRAGMENT_DIRECTORY = 'module/.changelog';
  assert.equal(await checkoutPaths(input), '');
});

for (const operation of ['version', 'publish']) {
  test(`${operation} limits only the built-in tag-based inputs`, async () => {
    const options = {
      FF_OPERATION: operation, FF_WORKING_DIRECTORY: '.', FF_TEMPLATE: 'keep-a-changelog',
      FF_BASE_REF: 'HEAD', FF_SOURCE: 'tags', FF_BASE: '', FF_HEAD: '',
    };
    const input = fixture(options);
    assert.equal(await checkoutPaths(input), patterns);
    assert.deepEqual(input.requests, []);
    for (const changes of [
      { FF_TEMPLATE: 'template.php' }, { FF_BASE_REF: 'main' }, { FF_WORKING_DIRECTORY: 'lib' },
      { FF_REPOSITORY: 'other/repo' }, { FF_GENERATED_FILES: '["dist/changelog"]' }, { FF_SOURCE: 'auto' },
      { FF_FRAGMENT_DIRECTORY: 'changes' }, { FF_CHANGELOG_FILE: 'history.md' }, { FF_SOURCE: 'github' },
    ]) assert.equal(await checkoutPaths(fixture({ ...options, ...changes })), '');
  });
}

test('post-version feedback requires a fresh managed snapshot and a simple consolidation', async () => {
  const history = { filename: 'CHANGELOG.md', status: 'modified' };
  const deletion = { filename: '.changelog/fix-1.md', status: 'removed' };
  function snapshot(files = [history, deletion], eventName = 'push') {
    const input = fixture({ FF_OPERATION: 'pr-status', FF_VERSION_HEAD: 'true' }, files);
    input.context = { ...input.context, payload: {}, eventName };
    return input;
  }
  for (const event of ['push', 'workflow_dispatch']) {
    assert.equal(await checkoutPaths(snapshot(undefined, event)), patterns);
  }
  for (const files of [
    [deletion], [{ ...history, status: 'added' }, deletion], [history, { ...deletion, status: 'modified' }],
    [history, { ...deletion, previous_filename: 'old' }], [history, { ...deletion, filename: '.changelog/AGENTS.md' }],
    [history, { ...deletion, filename: '.changelog/nested/old.md' }], [history, { ...deletion, filename: 'src/file' }],
    [history, ...Array(299).fill(deletion)],
  ]) assert.equal(await checkoutPaths(snapshot(files)), '');
  for (const changes of [
    { FF_VERSION_HEAD: '' }, { FF_BASE: 'c'.repeat(40) }, { FF_OPERATION: 'check' },
    { FF_GENERATED_FILES: '["dist/tool"]' }, { FF_HEAD: 'main' },
  ]) {
    const input = snapshot();
    Object.assign(input.env, changes);
    assert.equal(await checkoutPaths(input), '');
  }
  assert.equal(await checkoutPaths(snapshot(undefined, 'pull_request_target')), '');
});
