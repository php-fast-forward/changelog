import { createAppAuth } from '@octokit/auth-app';
import type { Target } from './settings';

const central = 'php-fast-forward/changelog';
const workflow = 'repository-app-check.yml';
const dispatchPath = `/repos/${central}/actions/workflows/${workflow}`;
const checkName = 'Changelog App';
const sha = /^[0-9a-f]{40}$/;

type Repository = { id: number; full_name: string; private: boolean };
type IssueEvent = { id: number; event: string; label?: { name: string } };
type Check = { id: number; app: { id: number }; head_sha: string; external_id: string; name: string };
type Run = {
  id: number; path: string; event: string; display_title: string; head_branch: string;
  head_sha: string; actor: { id: number }; repository: { id: number }; run_attempt: number;
};
type CheckState = 'in_progress' | 'success' | 'failure' | 'cancelled' | 'timed_out' | 'action_required';

export class GitHubError extends Error {
  readonly status: number;
  readonly retryAfter: number;

  constructor(status: number, retryAfter = 0) {
    super(`GitHub request failed (${status})`);
    this.status = status;
    this.retryAfter = retryAfter;
  }
}

function positiveId(id: number) {
  if (!Number.isSafeInteger(id) || id < 1) throw new Error('Invalid GitHub ID');
  return id;
}

async function api<T>(path: string, token?: string, method = 'GET', body?: object): Promise<T> {
  const response = await fetch(`https://api.github.com${path}`, {
    method, redirect: 'error', signal: AbortSignal.timeout(10_000),
    headers: {
      'User-Agent': 'fast-forward-changelog', 'X-GitHub-Api-Version': '2026-03-10',
      Accept: 'application/vnd.github+json', 'Content-Type': 'application/json',
      ...(token && { Authorization: `Bearer ${token}` }),
    },
    ...(body && { body: JSON.stringify(body) }),
  });
  if (!response.ok) {
    const retry = Number(response.headers.get('retry-after')) * 1000;
    const reset = response.headers.get('x-ratelimit-remaining') === '0'
      ? Number(response.headers.get('x-ratelimit-reset')) * 1000 - Date.now() : 0;
    throw new GitHubError(response.status, Math.max(0, retry || 0, reset || 0));
  }
  return response.json<T>();
}

// Partial results cannot establish grant history or uniqueness of checks and runs.
async function pages<T>(read: (page: number) => Promise<T[]>): Promise<T[]> {
  const result: T[] = [];
  for (let page = 1; page <= 10; page++) {
    const records = await read(page);
    if (!Array.isArray(records)) throw new Error('Invalid GitHub page');
    result.push(...records);
    if (records.length < 100) return result;
  }
  throw new Error('GitHub result exceeds the verification limit');
}

export class GitHub {
  private readonly env: Env;
  private readonly target: Target;

  constructor(env: Env, target: Target) {
    this.env = env;
    this.target = target;
  }

  private async token(scope: 'read' | 'checks' | 'dispatch'): Promise<string> {
    const { env, target } = this;
    const dispatch = scope === 'dispatch';
    const installation = dispatch ? Number(env.DISPATCH_INSTALLATION_ID) : target.installation;
    const id = dispatch ? Number(env.EXECUTOR_REPOSITORY_ID) : target.repositoryId;
    const name = dispatch ? central : target.repository;
    const permissions: Record<string, string> = dispatch ? { actions: 'write' }
      : scope === 'checks' ? { checks: 'write' }
      : { contents: 'read', pull_requests: 'read', issues: 'read' };
    const auth = createAppAuth({
      appId: positiveId(Number(dispatch ? env.DISPATCH_APP_ID : env.APP_ID)),
      privateKey: dispatch ? env.DISPATCH_PRIVATE_KEY : env.APP_PRIVATE_KEY,
    });
    const app = await auth({ type: 'app' });
    const grant = await api<{ token: string; repositories: Repository[]; permissions: Record<string, string> }>(
      `/app/installations/${positiveId(installation)}/access_tokens`, app.token, 'POST',
      { repository_ids: [positiveId(id)], permissions },
    );
    const repo = grant.repositories?.[0];
    if (!repo || grant.repositories.length !== 1 || repo.id !== id || repo.private !== false ||
        repo.full_name.toLowerCase() !== name.toLowerCase() || !grant.token ||
        Object.entries(grant.permissions).some(([key, value]) => value !== (key === 'metadata' ? 'read' : permissions[key])) ||
        Object.keys(permissions).some(key => grant.permissions[key] !== permissions[key])) {
      throw new Error('GitHub installation scope mismatch');
    }
    return grant.token;
  }

  readToken(): Promise<string> {
    return this.token('read');
  }

  async snapshot(pr: number) {
    const pullPath = `/repos/${this.target.repository}/pulls/${positiveId(pr)}`;
    const token = await this.readToken();
    const pull = await api<{
      number: number; state: string; user: { id: number };
      head: { sha: string; ref: string }; base: { sha: string; ref: string; repo: Repository };
      labels: { name: string }[];
    }>(pullPath, token);
    const { base, head } = pull;
    if (pull.number !== pr || base.repo.id !== this.target.repositoryId || base.repo.private !== false) {
      throw new Error('Unexpected pull request');
    }
    if (pull.state === 'closed') return null;
    if (pull.state !== 'open' || !sha.test(head.sha) || !sha.test(base.sha) || !base.ref) {
      throw new Error('Incomplete pull request');
    }
    const labels = pull.labels.map(label => label.name).sort();
    const { settings } = this.target;
    // The final label set cannot reveal a grant applied and withdrawn during validation.
    const path = `/repos/${this.target.repository}/issues/${pr}/events?per_page=100`;
    const events = await pages(page => api<IssueEvent[]>(`${path}&page=${page}`, token));
    const grants: number[] = [];
    for (const item of events) {
      if (typeof item?.event !== 'string' || !item.event) throw new Error('Invalid issue event');
      if (item.event !== 'labeled' && item.event !== 'unlabeled') continue;
      const name = item.label?.name;
      if (typeof name !== 'string' || !name) throw new Error('Invalid label event');
      if (name === settings['waiver-label'] || name === settings['maintenance-label']) {
        grants.push(positiveId(item.id));
      }
    }
    const policy = JSON.stringify([pull.user.id, head.ref, labels, grants.sort((a, b) => a - b)]);
    return { head: head.sha, base: base.sha, branch: base.ref, policy };
  }

  async openPulls(branch: string): Promise<number[]> {
    const token = await this.readToken();
    const path = `/repos/${this.target.repository}/pulls?state=open&base=${encodeURIComponent(branch)}`;
    const pulls = await pages(page => api<{ number: number }[]>(`${path}&per_page=100&page=${page}`, token));
    return pulls.map(pull => positiveId(pull.number));
  }

  async createCheck(head: string, externalId: string): Promise<number> {
    if (!sha.test(head)) throw new Error('Invalid check revision');
    const token = await this.token('checks');
    const path = `/repos/${this.target.repository}/commits/${head}/check-runs`;
    const query = `filter=all&app_id=${this.env.APP_ID}&check_name=${encodeURIComponent(checkName)}`;
    const checks = await pages(async page => (await api<{ check_runs: Check[] }>(
      `${path}?${query}&per_page=100&page=${page}`, token,
    )).check_runs);
    const matches = checks.filter(check => check.external_id === externalId && check.name === checkName &&
      check.app.id === Number(this.env.APP_ID) && check.head_sha === head);
    if (matches.length > 1) throw new Error('Ambiguous check');
    const check = matches[0] ?? await api<Check>(`/repos/${this.target.repository}/check-runs`, token, 'POST', {
      name: checkName, head_sha: head, external_id: externalId, status: 'queued',
    });
    return positiveId(check.id);
  }

  async updateCheck(id: number, status: CheckState, summary: string): Promise<void> {
    await api(`/repos/${this.target.repository}/check-runs/${positiveId(id)}`, await this.token('checks'), 'PATCH', {
      ...(status === 'in_progress' ? { status } : { status: 'completed', conclusion: status }),
      output: { title: checkName, summary },
    });
  }

  async dispatch(jobId: string, beforeSend: () => void): Promise<number> {
    const token = await this.token('dispatch');
    const main = await api<{ object: { sha: string } }>(`/repos/${central}/git/ref/heads/main`, token);
    if (!sha.test(this.env.EXECUTOR_SHA) || main.object.sha !== this.env.EXECUTOR_SHA) {
      throw new Error('Executor revision requires review');
    }
    beforeSend();
    const run = await api<{ workflow_run_id: number }>(`${dispatchPath}/dispatches`, token,
      'POST', { ref: 'main', inputs: { job_id: jobId } });
    return positiveId(run.workflow_run_id);
  }

  async reconcile(jobId: string): Promise<number | null> {
    const token = await this.token('dispatch');
    const query = `event=workflow_dispatch&branch=main&head_sha=${this.env.EXECUTOR_SHA}`;
    const runs = await pages(async page => (await api<{ workflow_runs: Run[] }>(
      `${dispatchPath}/runs?${query}&per_page=100&page=${page}`, token,
    )).workflow_runs);
    const matches = runs.filter(run => run.display_title === `Changelog App ${jobId}` &&
      run.path === `.github/workflows/${workflow}` && run.event === 'workflow_dispatch' &&
      run.head_branch === 'main' && run.head_sha === this.env.EXECUTOR_SHA && run.run_attempt === 1 &&
      run.actor.id === Number(this.env.DISPATCH_ACTOR_ID) && run.repository.id === Number(this.env.EXECUTOR_REPOSITORY_ID));
    if (matches.length > 1) throw new Error('Ambiguous workflow run');
    return matches[0] ? positiveId(matches[0].id) : null;
  }
}
