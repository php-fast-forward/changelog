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
  const context = {
    repo: { owner: 'example', repo: 'consumer' },
    eventName: env.FF_OPERATION === 'pr-status' ? 'pull_request_target' : 'pull_request',
    payload: { pull_request: { head: { ref: 'fix', sha: head }, base: { sha: base } } },
  };
  const outputs = {};
  const core = { setOutput(name, value) { outputs[name] = value; } };
  const requests = [];
  const github = { rest: { repos: { compareCommitsWithBasehead: async request => {
    requests.push(request);
    return { data: { merge_base_commit: { sha: base }, files } };
  } } } };
  return { github, context, env, core, outputs, requests };
}

async function expectFullCheckout(input) {
  assert.equal(await checkoutPaths(input), '');
  assert.deepEqual(input.outputs, {});
  assert.deepEqual(input.requests, []);
}

for (const operation of ['check', 'pr-status']) {
  test(operation + ' prepares the exact PR diff without consulting the REST file list', async () => {
    for (const [eventBase, files] of [
      [base, []],
      [base, Array.from({ length: 301 }, (_, i) => ({ filename: 'part-' + i, status: 'added' }))],
      [base, [{ filename: 'unrelated', status: 'removed' }, { filename: 'other', status: 'renamed', previous_filename: 'old' }]],
      [base, [{ filename: '.changelog/old.md', status: 'modified' }, { filename: 'CHANGELOG.md', status: 'modified' }]],
      ['c'.repeat(40), [{ filename: '.changelog/note.md', status: 'added' }]], // Diverged from the API merge base.
    ]) {
      const input = fixture({ FF_OPERATION: operation, FF_BASE: eventBase }, files);
      input.context.payload.pull_request.base.sha = eventBase;
      input.context.payload.pull_request.changed_files = files.length;
      assert.equal(await checkoutPaths(input), patterns);
      assert.deepEqual(input.outputs, { 'prepare-diff': 'true' });
      assert.deepEqual(input.requests, []);
    }
  });

  test(operation + ' keeps a full checkout outside the ordinary matching snapshot', async () => {
    for (const overrides of [
      { FF_FRAGMENT_DIRECTORY: 'lib/.changelog' }, { FF_CHANGELOG_FILE: 'changelog.md' },
      { FF_CHANGELOG_FILE: 'CHANGELOG.md\n/*' }, { FF_GENERATED_FILES: '["dist/tool"]' },
      { FF_BASE: '' }, { FF_REPOSITORY: 'other/repo' }, { FF_MANAGED_BRANCH: 'fix' },
      { FF_BASE: 'c'.repeat(40) }, { FF_HEAD: 'd'.repeat(40) },
    ]) {
      await expectFullCheckout(fixture({ FF_OPERATION: operation, ...overrides }));
    }
    for (const pr of [
      undefined, {}, { head: { ref: 'fix', sha: head } },
      { head: { sha: head }, base: { sha: base } }, { head: { ref: 'fix' }, base: { sha: base } },
    ]) {
      const input = fixture({ FF_OPERATION: operation });
      input.context.payload.pull_request = pr;
      await expectFullCheckout(input);
    }
    const invalid = fixture({ FF_OPERATION: operation, FF_HEAD: 'main' });
    invalid.context.payload.pull_request.head.sha = 'main';
    await expectFullCheckout(invalid);
  });
}

test('Dependabot only needs the base and never compares the live PR', async () => {
  const input = fixture({ FF_OPERATION: 'dependabot', FF_HEAD: '', FF_BASE: '' });
  assert.equal(await checkoutPaths(input), patterns);
  assert.deepEqual(input.outputs, {});
  assert.deepEqual(input.requests, []);
  input.env.FF_FRAGMENT_DIRECTORY = 'module/.changelog';
  assert.equal(await checkoutPaths(input), '');
});

test('version preparation limits only the built-in tag-based inputs', async () => {
  const options = {
    FF_OPERATION: 'version', FF_WORKING_DIRECTORY: '.', FF_TEMPLATE: 'keep-a-changelog',
    FF_BASE_REF: 'HEAD', FF_SOURCE: 'tags', FF_BASE: '', FF_HEAD: '',
  };
  const input = fixture(options);
  assert.equal(await checkoutPaths(input), patterns);
  assert.deepEqual(input.outputs, {});
  assert.deepEqual(input.requests, []);
  for (const changes of [
    { FF_TEMPLATE: 'template.php' }, { FF_BASE_REF: 'main' }, { FF_WORKING_DIRECTORY: 'lib' },
    { FF_REPOSITORY: 'other/repo' }, { FF_GENERATED_FILES: '["dist/tool"]' }, { FF_SOURCE: 'auto' },
    { FF_FRAGMENT_DIRECTORY: 'changes' }, { FF_CHANGELOG_FILE: 'history.md' },
  ]) assert.equal(await checkoutPaths(fixture({ ...options, ...changes })), '');
});

test('post-version feedback requires a fresh managed snapshot and a simple consolidation', async () => {
  const history = { filename: 'CHANGELOG.md', status: 'modified' };
  const deletion = { filename: '.changelog/fix-1.md', status: 'removed' };
  function snapshot(files = [history, deletion], eventName = 'push') {
    const input = fixture({ FF_OPERATION: 'pr-status', FF_VERSION_HEAD: 'true' }, files);
    input.context = { ...input.context, payload: {}, eventName };
    return input;
  }
  for (const event of ['push', 'workflow_dispatch']) {
    const input = snapshot(undefined, event);
    assert.equal(await checkoutPaths(input), patterns);
    assert.deepEqual(input.outputs, {});
    assert.deepEqual(input.requests, [{ owner: 'example', repo: 'consumer', basehead: base + '...' + head, page: 1, per_page: 1 }]);
  }
  for (const files of [
    [], null, [deletion], [{ ...history, status: 'added' }, deletion], [history, { ...deletion, status: 'modified' }],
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
  const unavailable = snapshot();
  unavailable.github.rest.repos.compareCommitsWithBasehead = async () => { throw new Error('unavailable'); };
  assert.equal(await checkoutPaths(unavailable), '');
  assert.deepEqual(unavailable.outputs, {});
});
