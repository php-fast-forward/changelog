import { Webhooks } from '@octokit/webhooks';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import worker from '../../../src/index';

vi.mock('../../../src/repository-jobs', () => ({ RepositoryJobs: class {} }));
vi.mock('../../../src/settings', () => ({
  targets: () => [
    { installation: 10, repositoryId: 7, branch: 'main' },
    { installation: 10, repositoryId: 8, branch: 'stable' },
    { installation: 11, repositoryId: 9, branch: 'main' },
  ],
}));

const secret = 'synthetic-webhook-secret';
const hooks = new Webhooks({ secret });
const enqueue = vi.fn();
const getByName = vi.fn(() => ({ enqueue }));
const env = { APP_ID: '5', WEBHOOK_SECRET: secret, REPOSITORY_JOBS: { getByName } } as unknown as Env;
const endpoint = 'https://worker.example/github/webhooks';
const target = { installation: { id: 10 }, repository: { id: 7 } };
const opened = { ...target, action: 'opened', number: 42 };

async function send(event: string, payload: unknown, signature?: string) {
  const body = typeof payload === 'string' ? payload : JSON.stringify(payload);
  const headers = {
    'content-type': 'application/json; charset=utf-8',
    'x-github-event': event,
    'x-github-delivery': 'delivery-1',
    'x-hub-signature-256': signature ?? await hooks.sign(body),
  };
  return worker.fetch(new Request(endpoint, { method: 'POST', body, headers }), env);
}

beforeEach(() => vi.clearAllMocks());

describe('GitHub webhook ingress', () => {
  it('verifies the original bytes and waits for durable acceptance', async () => {
    const raw = JSON.stringify({ ...opened, title: 'José' }, null, 2);
    const signed = await hooks.sign(raw);
    expect((await send('pull_request', raw.trim() + ' ', signed)).status).toBe(401);
    expect(enqueue).not.toHaveBeenCalled();
    expect((await send('pull_request', raw, signed)).status).toBe(202);
    expect(getByName).toHaveBeenCalledWith('10:7');
    expect(enqueue).toHaveBeenCalledWith('delivery-1', { installation: 10, repositoryId: 7 }, { type: 'pr', pr: 42 });
    enqueue.mockRejectedValueOnce(new Error('private detail'));
    const failed = await send('pull_request', opened);
    expect(failed.status).toBe(503);
    expect(await failed.text()).toBe('');
  });

  it('handles ping, unrelated events, non-allowlisted targets and irrelevant branches without queuing', async () => {
    expect((await send('ping', {})).status).toBe(200);
    expect((await send('issues', opened)).status).toBe(204);
    expect((await send('pull_request', { ...opened, repository: { id: 9 } })).status).toBe(204);
    expect((await send('pull_request', { ...opened, action: 'assigned' })).status).toBe(204);
    expect((await send('push', { ...target, ref: 'refs/heads/topic' })).status).toBe(204);
    expect(getByName).not.toHaveBeenCalled();
  });

  it('rechecks only the configured base and accepts reruns only from this app', async () => {
    const rerun = { ...target, action: 'rerequested', check_run: { id: 43, app: { id: 5 } } };
    expect((await send('check_run', { ...rerun, action: 'completed' })).status).toBe(204);
    expect((await send('check_run', { ...rerun, check_run: { id: 43, app: { id: 6 } } })).status).toBe(204);
    expect((await send('push', { ...target, ref: 'refs/heads/main' })).status).toBe(202);
    expect((await send('check_run', rerun)).status).toBe(202);
    expect(enqueue.mock.calls.map(call => call[2])).toEqual([{ type: 'push' }, { type: 'rerun', check: 43 }]);
  });

  it('routes a signed suite rerun by head even without a PR list', async () => {
    const head = 'a'.repeat(40);
    const suite = { app: { id: 5 }, head_sha: head };
    const request = { ...target, action: 'rerequested', check_suite: suite };
    expect((await send('check_suite', request, 'sha256=' + '0'.repeat(64))).status).toBe(401);
    expect((await send('check_suite', { ...request, action: 'completed' })).status).toBe(204);
    expect((await send('check_suite', { ...request, check_suite: { ...suite, app: { id: 6 } } })).status).toBe(204);
    expect((await send('check_suite', { ...request, installation: { id: 11 } })).status).toBe(204);
    expect((await send('check_suite', { ...request, repository: { id: 9 } })).status).toBe(204);
    expect(enqueue).not.toHaveBeenCalled();
    expect((await send('check_suite', request)).status).toBe(202);
    expect(getByName).toHaveBeenCalledWith('10:7');
    expect(enqueue).toHaveBeenCalledWith('delivery-1', { installation: 10, repositoryId: 7 }, { type: 'suite', head });
  });

  it('rejects malformed suite reruns without scheduling work', async () => {
    const app = { id: 5 };
    for (const check_suite of [undefined, {}, { app }, { app, head_sha: 'HEAD' },
      { app, head_sha: 'A'.repeat(40) }, { app, head_sha: ['a'.repeat(40)] }, { head_sha: 'a'.repeat(40) }]) {
      expect((await send('check_suite', { ...target, action: 'rerequested', check_suite })).status).toBe(400);
    }
    expect(enqueue).not.toHaveBeenCalled();
  });

  it('scopes removals and suspension to affected repositories in the installation', async () => {
    const removed = { ...target, action: 'removed', repositories_removed: [{ id: 8 }, { id: 9 }] };
    await send('installation_repositories', removed);
    expect(getByName.mock.calls).toEqual([['10:8']]);
    await send('installation', { ...target, action: 'suspend' });
    expect(getByName.mock.calls).toEqual([['10:8'], ['10:7'], ['10:8']]);
    expect(enqueue.mock.calls.every(call => call[2].type === 'revoke')).toBe(true);
  });

  it('reconciles GitHub installation selection and access restoration events', async () => {
    const changed = { ...target, action: 'removed', repositories_removed: [] };
    expect((await send('installation', changed)).status).toBe(204);
    expect((await send('installation_repositories', changed)).status).toBe(202);
    expect(getByName.mock.calls).toEqual([['10:7'], ['10:8']]);
    await send('installation_repositories', { ...target, action: 'added', repositories_added: [{ id: 8 }] });
    expect(enqueue).toHaveBeenLastCalledWith('delivery-1', { installation: 10, repositoryId: 8 }, { type: 'push' });
  });

  it('rejects malformed and oversized requests without forwarding them', async () => {
    expect((await worker.fetch(new Request(endpoint), env)).status).toBe(405);
    expect((await worker.fetch(new Request(endpoint + '/unknown'), env)).status).toBe(404);
    expect((await send('pull_request', '{')).status).toBe(400);
    expect((await send('pull_request', target)).status).toBe(400);
    expect((await send('push', target)).status).toBe(400);
    expect((await send('installation_repositories', { ...target, action: 'removed' })).status).toBe(400);
    expect((await send('pull_request', { ...opened, number: -1 })).status).toBe(400);
    expect((await send('pull_request', 'x'.repeat(1024 * 1024 + 1), 'invalid')).status).toBe(413);
    expect(getByName).not.toHaveBeenCalled();
  });
});
