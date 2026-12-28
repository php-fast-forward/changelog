import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { GitHub } from '../../../src/github';
import { targets } from '../../../src/settings';

vi.mock('@octokit/auth-app', () => ({
  createAppAuth: ({ appId }: { appId: number }) => async () => ({ token: `app-${appId}` }),
}));

const head = 'a'.repeat(40);
const base = 'b'.repeat(40);
const env = {
  APP_ID: '1', APP_PRIVATE_KEY: 'test', DISPATCH_APP_ID: '2', DISPATCH_PRIVATE_KEY: 'test',
  DISPATCH_INSTALLATION_ID: '3', DISPATCH_ACTOR_ID: '4', EXECUTOR_REPOSITORY_ID: '5', EXECUTOR_SHA: base,
} as Env;
function configuredTarget(settings: Record<string, string> = {}) {
  const entry = { installation: 6, repositoryId: 7, repository: 'example/widgets', branch: 'main', settings };
  return targets({ REPOSITORIES: JSON.stringify([entry]) })[0]!;
}
const target = configuredTarget();
const repo = { id: 7, full_name: target.repository, private: false };
const central = { id: 5, full_name: 'php-fast-forward/changelog', private: false };
const pull = {
  number: 10, state: 'open', head: { sha: head, ref: 'contribution' }, base: { sha: base, ref: 'main', repo },
  labels: [{ name: 'b' }, { name: 'a' }], updated_at: '2026-01-01T00:00:00Z', user: { id: 8 },
};
const read = { contents: 'read', pull_requests: 'read', issues: 'read' };
const checks = { checks: 'write' };
const actions = { actions: 'write' };
const run = {
  id: 32, path: '.github/workflows/repository-app-check.yml', event: 'workflow_dispatch',
  display_title: 'Changelog App job', head_branch: 'main', head_sha: base, run_attempt: 1,
  actor: { id: 4 }, repository: central,
};
const check = { id: 55, app: { id: 1 }, name: 'Changelog App', head_sha: head, external_id: 'job' };
const client = new GitHub(env, target);
const http = vi.fn<typeof fetch>();

function send(data: unknown) {
  http.mockResolvedValueOnce(Response.json(data));
}

function grant(permissions: Record<string, string>, repository = repo) {
  send({ token: 'scoped', permissions: { ...permissions, metadata: 'read' }, repositories: [repository] });
}

function request(index: number) {
  const [url, init] = http.mock.calls[index]!;
  return { url, method: init?.method, headers: init?.headers, body: init?.body && JSON.parse(String(init.body)) };
}

beforeEach(() => {
  http.mockReset();
  vi.stubGlobal('fetch', http);
});
afterEach(() => { vi.unstubAllGlobals(); });

describe('installation access and PR evidence', () => {
  it('grants only the target repository and the three read permissions to the runner', async () => {
    grant(read);
    expect(await client.readToken()).toBe('scoped');
    expect(request(0)).toMatchObject({
      url: 'https://api.github.com/app/installations/6/access_tokens', method: 'POST',
      headers: { Authorization: 'Bearer app-1' }, body: { repository_ids: [7], permissions: read },
    });
    expect(request(0).body.permissions).toEqual(read);
  });

  it.each([{ ...repo, id: 8 }, { ...repo, private: true }, { ...repo, full_name: 'other/widgets' }])(
    'rejects a different or private repository', async repository => {
      grant(read, repository);
      await expect(client.readToken()).rejects.toThrow('scope mismatch');
    },
  );

  it('refuses to hand a token with write access to the runner', async () => {
    grant({ ...read, ...checks });
    await expect(client.readToken()).rejects.toThrow('scope mismatch');
  });

  it('binds the head, base, author and label set independently of response order', async () => {
    grant(read); send(pull); send([]);
    const snapshot = await client.snapshot(10);
    expect(snapshot).toMatchObject({ head, base, branch: 'main' });
    grant(read); send({ ...pull, labels: [...pull.labels].reverse() }); send([]);
    expect(await client.snapshot(10)).toEqual(snapshot);
    grant(read); send({ ...pull, labels: [] }); send([]);
    expect(await client.snapshot(10)).not.toEqual(snapshot);
    grant(read); send({ ...pull, state: 'closed' });
    expect(await client.snapshot(10)).toBeNull();
  });

  it('ignores comments and unrelated label events in the revision', async () => {
    grant(read); send(pull); send([]);
    const original = await client.snapshot(10);
    grant(read); send({ ...pull, updated_at: '2026-01-01T00:00:05Z' });
    send([{ id: 1, event: 'labeled', label: { name: 'other' } }, { id: 2, event: 'unlabeled', label: { name: 'other' } }]);
    expect(await client.snapshot(10)).toEqual(original);
  });

  it('detects a temporary grant withdrawn before refresh, even on a later page', async () => {
    grant(read); send(pull); send([]);
    const original = await client.snapshot(10);
    const label = { name: 'changelog-not-required' };
    grant(read); send(pull); send(Array(100).fill({ event: 'mentioned' }));
    send([{ id: 101, event: 'labeled', label }, { id: 102, event: 'unlabeled', label }]);
    expect(await client.snapshot(10)).not.toEqual(original);
    expect(request(6)).toMatchObject({
      url: `https://api.github.com/repos/${repo.full_name}/issues/10/events?per_page=100&page=2`,
      headers: { Authorization: 'Bearer scoped' }, method: 'GET',
    });
  });

  it.each([
    { history: '' },
    { history: [{ event: 'labeled', id: 1 }] },
    { history: [{ event: 'unlabeled', label: { name: 'changelog-maintenance' } }] },
    { history: [{ id: 1 }] },
  ])('rejects incomplete label history %j', async ({ history }) => {
    grant(read); send(pull); send(history);
    await expect(client.snapshot(10)).rejects.toThrow('Invalid');
  });

  it.each([
    ['waiver-label', 'changelog-not-required'],
    ['maintenance-label', 'changelog-maintenance'],
  ])('rechecks active %s grants under default and custom settings', async (key, label) => {
    const custom = new GitHub(env, configuredTarget({ [key]: 'approved' }));
    for (const [api, name] of [[client, label], [custom, 'approved']] as const) {
      const granted = { ...pull, labels: [{ name }] };
      const assigned = { id: 1, event: 'labeled', label: { name } };
      grant(read); send(granted); send([assigned]);
      const original = await api.snapshot(10);
      grant(read); send({ ...granted, updated_at: '2026-01-01T00:00:05Z' }); send([assigned]);
      expect(await api.snapshot(10)).toEqual(original);
      grant(read); send(granted);
      send([assigned, { ...assigned, id: 2, event: 'unlabeled' }, { ...assigned, id: 3 }]);
      expect(await api.snapshot(10)).not.toEqual(original);
    }
  });

  it('rejects a PR belonging to a different repository', async () => {
    grant(read); send({ ...pull, base: { ...pull.base, repo: central } });
    await expect(client.snapshot(10)).rejects.toThrow('Unexpected pull request');
  });

  it('stops on invalid IDs or incomplete revision evidence', async () => {
    await expect(client.snapshot(0)).rejects.toThrow('Invalid GitHub ID');
    await expect(client.createCheck('main', 'job')).rejects.toThrow('Invalid check revision');
    expect(http).not.toHaveBeenCalled();
    grant(read); send({ ...pull, head: { sha: 'main' } });
    await expect(client.snapshot(10)).rejects.toThrow('Incomplete pull request');
  });

  it('includes every page when the base branch moves', async () => {
    grant(read);
    send(Array.from({ length: 100 }, (_, i) => ({ number: i + 1 })));
    send([{ number: 101 }]);
    expect(await client.openPulls('release/v1')).toHaveLength(101);
    expect(request(2).url).toContain('base=release%2Fv1&per_page=100&page=2');
  });
});

describe('check ownership', () => {
  it('creates a queued check and recovers it on redelivery', async () => {
    grant(checks); send({ check_runs: [{ ...check, app: { id: 9 } }] }); send(check);
    expect(await client.createCheck(head, 'job')).toBe(55);
    expect(request(2).body).toEqual({ name: check.name, head_sha: head, external_id: 'job', status: 'queued' });
    grant(checks); send({ check_runs: [check] });
    expect(await client.createCheck(head, 'job')).toBe(55);
    expect(http).toHaveBeenCalledTimes(5);
  });

  it('refuses ambiguous ownership or incomplete GitHub pagination', async () => {
    grant(checks); send({ check_runs: [check, { ...check, id: 56 }] });
    await expect(client.createCheck(head, 'job')).rejects.toThrow('Ambiguous check');
    grant(checks);
    for (let page = 0; page < 10; page++) send({ check_runs: Array(100).fill(check) });
    await expect(client.createCheck(head, 'job')).rejects.toThrow('verification limit');
  });

  it('reports progress and conclusions on the same check', async () => {
    grant(checks); send({});
    await client.updateCheck(55, 'in_progress', 'Validating');
    expect(request(1).body).not.toHaveProperty('conclusion');
    grant(checks); send({});
    await client.updateCheck(55, 'failure', 'Missing fragment');
    expect(request(3)).toMatchObject({
      url: 'https://api.github.com/repos/example/widgets/check-runs/55', method: 'PATCH',
      body: { status: 'completed', conclusion: 'failure', output: { summary: 'Missing fragment' } },
    });
  });
});

describe('central workflow', () => {
  it('dispatches only the opaque ID with a separate installation', async () => {
    grant(actions, central); send({ object: { sha: base } }); send({ workflow_run_id: 32 });
    const beforeSend = vi.fn();
    expect(await client.dispatch('job', beforeSend)).toBe(32);
    expect(beforeSend).toHaveBeenCalledOnce();
    expect(request(0)).toMatchObject({
      url: 'https://api.github.com/app/installations/3/access_tokens', headers: { Authorization: 'Bearer app-2' },
    });
    expect(request(0).body).toEqual({ repository_ids: [5], permissions: actions });
    expect(request(1)).toMatchObject({
      method: 'GET', url: 'https://api.github.com/repos/php-fast-forward/changelog/git/ref/heads/main',
      headers: { Authorization: 'Bearer scoped' },
    });
    expect(request(2).body).toEqual({ ref: 'main', inputs: { job_id: 'job' } });
    expect(request(2).headers).toMatchObject({ Authorization: 'Bearer scoped', 'X-GitHub-Api-Version': '2026-03-10' });
  });

  it('does not dispatch an unreviewed central revision', async () => {
    grant(actions, central); send({ object: { sha: head } });
    const beforeSend = vi.fn();
    await expect(client.dispatch('job', beforeSend)).rejects.toThrow('requires review');
    expect(beforeSend).not.toHaveBeenCalled();
    expect(http).toHaveBeenCalledTimes(2);
    expect(request(1).method).toBe('GET');
  });

  it('leaves dispatch retryable when the revision or installation lookup fails', async () => {
    const beforeSend = vi.fn();
    grant(actions, central);
    http.mockRejectedValueOnce(new Error('Revision unavailable'));
    await expect(client.dispatch('job', beforeSend)).rejects.toThrow('Revision unavailable');
    http.mockResolvedValueOnce(new Response(null, { status: 503 }));
    await expect(client.dispatch('job', beforeSend)).rejects.toMatchObject({ status: 503 });
    expect(beforeSend).not.toHaveBeenCalled();
  });

  it('marks the dispatch immediately before a POST that loses its response', async () => {
    grant(actions, central); send({ object: { sha: base } });
    const beforeSend = vi.fn(() => http.mock.calls.length);
    http.mockRejectedValueOnce(new Error('Response lost'));
    await expect(client.dispatch('job', beforeSend)).rejects.toThrow('Response lost');
    expect(beforeSend).toHaveBeenCalledOnce();
    expect(beforeSend).toHaveReturnedWith(2);
    expect(request(2)).toMatchObject({ method: 'POST', url: expect.stringMatching(/\/dispatches$/) });
  });

  it('does not send the request if recording the dispatch fails', async () => {
    grant(actions, central); send({ object: { sha: base } });
    await expect(client.dispatch('job', () => { throw new Error('Storage unavailable'); }))
      .rejects.toThrow('Storage unavailable');
    expect(http).toHaveBeenCalledTimes(2);
  });

  it('ignores wrong actors, revisions and reruns and refuses ambiguous matches', async () => {
    grant(actions, central);
    send({ workflow_runs: [{ ...run, actor: { id: 8 } }, { ...run, head_sha: head }, { ...run, run_attempt: 2 }] });
    expect(await client.reconcile('job')).toBeNull();
    grant(actions, central); send({ workflow_runs: [run] });
    expect(await client.reconcile('job')).toBe(32);
    grant(actions, central); send({ workflow_runs: [run, { ...run, id: 33 }] });
    await expect(client.reconcile('job')).rejects.toThrow('Ambiguous');
  });

  it('preserves rate-limit timing without exposing response bodies', async () => {
    http.mockResolvedValueOnce(new Response('private details', { status: 429, headers: { 'retry-after': '30' } }));
    await expect(client.readToken()).rejects.toMatchObject({ status: 429, retryAfter: 30_000, message: 'GitHub request failed (429)' });
  });
});
