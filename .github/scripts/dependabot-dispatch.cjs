const { execFileSync } = require('node:child_process');
const { mkdtempSync, rmSync, writeFileSync } = require('node:fs');
const { join, resolve } = require('node:path');

const sha = /^[a-f0-9]{40}$/;
const bot = 'dependabot[bot]';

function assertSnapshot(pr, repository, number, head, base) {
  if (pr.number !== number || pr.state !== 'open'
      || pr.user?.login !== bot || pr.user?.type !== 'Bot'
      || pr.head?.repo?.full_name !== repository || pr.base?.repo?.full_name !== repository
      || pr.base.ref !== base || pr.head.ref === base || pr.head.sha !== head
      || !sha.test(pr.base.sha)) {
    throw new Error('Expected an open same-repository Dependabot PR at the supplied head and base.');
  }
}

async function collect({ github, context, core }) {
  const env = process.env;
  const number = Number(env.FF_PR_NUMBER);
  if (!/^[1-9][0-9]*$/.test(env.FF_PR_NUMBER) || !Number.isSafeInteger(number)
      || !sha.test(env.FF_HEAD_SHA) || !env.FF_BASE_BRANCH
      || context.eventName !== 'workflow_dispatch'
      || context.payload.repository?.default_branch !== env.FF_BASE_BRANCH
      || context.ref !== `refs/heads/${env.FF_BASE_BRANCH}`) {
    throw new Error('Invalid Dependabot recovery dispatch.');
  }
  const { owner, repo } = context.repo;
  const repository = `${owner}/${repo}`;
  const read = async () => (await github.rest.pulls.get({
    owner, repo, pull_number: number,
  })).data;
  const pr = await read();
  assertSnapshot(pr, repository, number, env.FF_HEAD_SHA, env.FF_BASE_BRANCH);

  // Give the pinned verifier live API data, never event artifacts or code from the PR.
  const directory = mkdtempSync(join(env.RUNNER_TEMP, 'changelog-dependabot-'));
  try {
    const event = join(directory, 'event.json');
    writeFileSync(event, JSON.stringify({ pull_request: pr }), { mode: 0o600 });
    execFileSync(process.execPath, [resolve('.dependabot-metadata/dist/index.js')], {
      env: {
        GITHUB_EVENT_PATH: event,
        GITHUB_REPOSITORY: repository,
        GITHUB_OUTPUT: env.GITHUB_OUTPUT,
        'INPUT_GITHUB-TOKEN': core.getInput('github-token', { required: true }),
        'INPUT_SKIP-VERIFICATION': 'false',
        'INPUT_SKIP-COMMIT-VERIFICATION': 'false',
      },
      stdio: 'inherit',
    });
    const latest = await read();
    assertSnapshot(latest, repository, number, env.FF_HEAD_SHA, env.FF_BASE_BRANCH);
    if (latest.base.sha !== pr.base.sha) throw new Error('The PR base moved during metadata verification.');
    core.setOutput('base-sha', pr.base.sha);
  } finally {
    rmSync(directory, { recursive: true, force: true });
  }
}

module.exports = { collect, assertSnapshot };
