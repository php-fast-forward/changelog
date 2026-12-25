const assert = require('node:assert/strict');
const { mkdtempSync, mkdirSync, readFileSync, writeFileSync, rmSync } = require('node:fs');
const { tmpdir } = require('node:os');
const { join } = require('node:path');
const { test } = require('node:test');
const { collect, assertSnapshot } = require('../../.github/scripts/dependabot-dispatch.cjs');

const repository = 'example/project';
const ref = { full_name: repository };
const head = 'a'.repeat(40);
const base = 'b'.repeat(40);
const pr = {
  number: 31,
  state: 'open',
  user: { login: 'dependabot[bot]', type: 'Bot' },
  head: { repo: ref, ref: 'dependabot/composer/update', sha: head },
  base: { repo: ref, ref: 'main', sha: base },
};

test('only the exact open same-repository Dependabot PR can be prepared', () => {
  assert.doesNotThrow(() => assertSnapshot(pr, repository, 31, head, 'main'));
  for (const bad of [
    { ...pr, state: 'closed' },
    { ...pr, user: { login: 'dependabot[bot]', type: 'User' } },
    { ...pr, head: { ...pr.head, sha: base } },
    { ...pr, head: { ...pr.head, ref: 'main' } },
    { ...pr, head: { ...pr.head, repo: { full_name: 'fork/project' } } },
    { ...pr, base: { ...pr.base, ref: 'other' } },
  ]) {
    assert.throws(() => assertSnapshot(bad, repository, 31, head, 'main'));
  }
});

test('dispatch runs the verifier with private live metadata and rechecks the head', async (t) => {
  const directory = mkdtempSync(join(tmpdir(), 'changelog-dispatch-test-'));
  const cwd = process.cwd();
  t.after(() => {
    process.chdir(cwd);
    rmSync(directory, { recursive: true, force: true });
  });
  process.chdir(directory);
  const output = join(directory, 'output');
  const vars = {
    FF_PR_NUMBER: '31', FF_HEAD_SHA: head, FF_BASE_BRANCH: 'main',
    RUNNER_TEMP: directory, GITHUB_OUTPUT: output,
  };
  for (const [key, value] of Object.entries(vars)) {
    const original = process.env[key];
    process.env[key] = value;
    t.after(() => {
      if (original === undefined) delete process.env[key];
      else process.env[key] = original;
    });
  }
  mkdirSync('.dependabot-metadata/dist', { recursive: true });
  writeFileSync('.dependabot-metadata/dist/index.js', `
    const assert = require('node:assert/strict');
    const fs = require('node:fs');
    const env = process.env;
    assert.equal(env['INPUT_SKIP-VERIFICATION'], 'false');
    assert.equal(env['INPUT_SKIP-COMMIT-VERIFICATION'], 'false');
    assert.equal(env['INPUT_GITHUB-TOKEN'], 'synthetic-token');
    assert.equal(JSON.parse(fs.readFileSync(env.GITHUB_EVENT_PATH)).pull_request.number, 31);
    assert.equal(fs.statSync(env.GITHUB_EVENT_PATH).mode & 0o777, 0o600);
    fs.appendFileSync(env.GITHUB_OUTPUT, 'dependency-names=example/runtime\\n');
  `);
  const context = {
    eventName: 'workflow_dispatch', ref: 'refs/heads/main',
    payload: { repository: { default_branch: 'main' } },
    repo: { owner: 'example', repo: 'project' },
  };
  let fresh = pr;
  let calls = 0;
  const github = { rest: { pulls: { get: async (request) => {
    assert.deepEqual(request, { owner: 'example', repo: 'project', pull_number: 31 });
    return { data: ++calls % 2 ? pr : fresh };
  } } } };
  const outputs = {};
  const core = {
    getInput: () => 'synthetic-token',
    setOutput: (key, value) => { outputs[key] = value; },
  };
  await collect({ github, context, core });
  assert.equal(readFileSync(output, 'utf8'), 'dependency-names=example/runtime\n');
  assert.equal(outputs['base-sha'], base);

  delete outputs['base-sha'];
  fresh = { ...pr, head: { ...pr.head, sha: base } };
  await assert.rejects(collect({ github, context, core }), /supplied head/);
  assert.equal(outputs['base-sha'], undefined);

  await assert.rejects(collect({
    github, context: { ...context, ref: 'refs/heads/topic' }, core,
  }), /Invalid Dependabot recovery dispatch/);
  assert.equal(calls, 4);
});
