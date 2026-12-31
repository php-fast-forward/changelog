const workflow = 'repository-changelog.yml';
const repository = 'php-fast-forward/changelog';
const gate = 'quality / Compiled CLI Matches Qualified Source';
const positive = value => Number.isSafeInteger(value) && value > 0;

function trusted(run, base, repoId) {
  return positive(run.id) && positive(run.run_attempt)
    && run.path === `.github/workflows/${workflow}`
    && run.head_branch === 'main' && run.head_sha === base
    && run.repository?.full_name === repository && run.repository.id === repoId
    && run.head_repository?.full_name === repository && run.head_repository.id === repoId
    && ['push', 'workflow_dispatch'].includes(run.event)
    && (run.status === 'completed' ? run.conclusion === 'success'
      : ['in_progress', 'queued', 'waiting', 'pending'].includes(run.status) && run.conclusion === null);
}

async function qualified(github, repo, run, attempt) {
  const { actions } = github.rest;
  const query = { ...repo, run_id: run.id, attempt_number: attempt };
  // A partial rerun can retain earlier artifacts. Verify the attempt that built these bytes.
  if (attempt !== run.run_attempt) {
    const { data } = await actions.getWorkflowRunAttempt(query);
    if (data.id !== run.id || data.run_attempt !== attempt || !trusted(data, run.head_sha, run.repository.id)) {
      return false;
    }
  }
  const jobs = await github.paginate(actions.listJobsForWorkflowRunAttempt, { ...query, per_page: 100 });
  const checks = jobs.filter(job => job.name === gate);
  if (checks.length > 1) throw new Error('Ambiguous PHAR qualification jobs.');
  const [job] = checks;
  return job?.run_id === run.id && job.run_attempt === attempt && job.head_sha === run.head_sha
    && job.status === 'completed' && job.conclusion === 'success';
}

module.exports = async ({ github, context, core }) => {
  const { FF_BASE: base, FF_ARTIFACT: requested } = process.env;
  const repoId = context.payload.repository?.id;
  const explicit = context.eventName === 'workflow_dispatch';
  if (`${context.repo.owner}/${context.repo.repo}` !== repository || !positive(repoId)
      || !/^[a-f0-9]{40}$/.test(base)
      || (explicit ? !/^[1-9][0-9]*$/.test(requested) || !positive(Number(requested))
        : context.eventName !== 'pull_request' || requested !== '')) {
    throw new Error('Invalid PHAR qualification context.');
  }

  const { actions } = github.rest;
  const page = { ...context.repo, per_page: 100 };
  const runs = await github.paginate(actions.listWorkflowRuns, {
    ...page, workflow_id: workflow, branch: 'main', head_sha: base,
  });
  for (const run of runs.sort((a, b) => b.id - a.id)) {
    if (!trusted(run, base, repoId)) continue;
    const artifacts = await github.paginate(actions.listWorkflowRunArtifacts, { ...page, run_id: run.id });
    for (let attempt = run.run_attempt; attempt > 0; attempt--) {
      const matches = artifacts.filter(item => item.name === `changelog-build-${base}-${attempt}`);
      if (!matches.length || (explicit && !matches.some(item => String(item.id) === requested))) continue;
      if (matches.length !== 1) throw new Error('Ambiguous PHAR artifacts for the same build attempt.');
      const { id, expired, workflow_run: origin } = matches[0];
      if (!positive(id) || expired !== false || origin?.id !== run.id
          || origin.repository_id !== repoId || origin.head_repository_id !== repoId
          || origin.head_branch !== 'main' || origin.head_sha !== base) continue;

      if (!await qualified(github, context.repo, run, attempt)) continue;
      core.setOutput('artifact', String(id));
      core.setOutput('run', String(run.id));
      return;
    }
  }
  throw new Error('No qualified PHAR artifact for the verified main revision.');
};
