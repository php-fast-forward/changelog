import { env } from 'cloudflare:workers';
import { reset, evictDurableObject, runDurableObjectAlarm, runInDurableObject } from 'cloudflare:test';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { GitHub } from '../../../src/github';

const identity = { installation: 1, repositoryId: 42 };
const pr = { type: 'pr', pr: 7 } as const;
const snapshot = { base: 'b'.repeat(40), head: 'c'.repeat(40), branch: 'main', policy: 'ordinary' };
const result = { base: snapshot.base, head: snapshot.head, attempt: 1, outcome: 'valid' } as const;
const repo = () => env.REPOSITORY_JOBS.getByName('1:42');

beforeEach(async () => {
  await reset();
  // Keep automatic alarms in the future while stepping the scheduler manually.
  vi.useFakeTimers({ toFake: ['Date'] });
  vi.setSystemTime(Date.now() + 3_600_000);
  vi.spyOn(GitHub.prototype, 'snapshot').mockResolvedValue(snapshot);
  vi.spyOn(GitHub.prototype, 'createCheck').mockResolvedValue(91);
  vi.spyOn(GitHub.prototype, 'updateCheck').mockResolvedValue(undefined);
  vi.spyOn(GitHub.prototype, 'readToken').mockResolvedValue('synthetic');
  vi.spyOn(GitHub.prototype, 'dispatch').mockImplementation(async (_, beforeSend) => {
    beforeSend();
    return 123;
  });
});
afterEach(() => {
  vi.useRealTimers();
  vi.restoreAllMocks();
});

async function start() {
  const stub = repo();
  await stub.enqueue('one', identity, pr);
  await runDurableObjectAlarm(stub);
  await runDurableObjectAlarm(stub);
  return vi.mocked(GitHub.prototype.dispatch).mock.calls[0][0];
}

it('persists concurrent deliveries and completes one check after eviction', async () => {
  const stub = repo();
  await Promise.all(['one', 'one', 'two'].map(id => stub.enqueue(id, identity, pr)));
  await evictDurableObject(stub);
  for (let i = 0; i < 3; i++) await runDurableObjectAlarm(repo());
  expect(GitHub.prototype.dispatch).toHaveBeenCalledTimes(1);
  const id = vi.mocked(GitHub.prototype.dispatch).mock.calls[0][0];
  expect((await repo().claim(id, 999)).status).toBe(403);
  const claims = await Promise.all([repo().claim(id, 123), repo().claim(id, 123)]);
  expect(claims.map(r => r.status).sort()).toEqual([200, 403]);
  expect(await claims.find(r => r.ok)!.json()).toMatchObject({ pr: 7, token: 'synthetic', head: snapshot.head });
  expect((await repo().result(id, 123, {...result, attempt: 2})).status).toBe(403);
  expect((await repo().result(id, 123, result)).status).toBe(202);
  await runDurableObjectAlarm(repo());
  expect((await repo().result(id, 123, result)).status).toBe(204);
  expect(GitHub.prototype.updateCheck).toHaveBeenLastCalledWith(91, 'success', expect.any(String));
});

it('supersedes a late result on a new head and schedules another validation', async () => {
  const id = await start();
  await repo().claim(id, 123);
  vi.mocked(GitHub.prototype.snapshot).mockResolvedValue({ ...snapshot, head: 'd'.repeat(40) });
  await repo().result(id, 123, result);
  await runDurableObjectAlarm(repo());
  await runDurableObjectAlarm(repo());
  expect(GitHub.prototype.updateCheck).toHaveBeenLastCalledWith(91, 'cancelled', expect.any(String));
  expect(GitHub.prototype.dispatch).toHaveBeenCalledTimes(2);
});

it('refuses an unrelated object and invalidates pending claims on removal', async () => {
  const id = await start();
  const other = env.REPOSITORY_JOBS.getByName('1:43');
  expect((await other.claim(id, 123)).status).toBe(403);
  await repo().enqueue('removed', identity, { type: 'revoke' });
  await runDurableObjectAlarm(repo());
  expect((await repo().claim(id, 123)).status).toBe(403);
  expect(GitHub.prototype.readToken).not.toHaveBeenCalled();
});

it('preserves a new delivery queued immediately after a revocation', async () => {
  const id = await start();
  await repo().enqueue('removed', identity, { type: 'revoke' });
  expect((await repo().claim(id, 123)).status).toBe(403);
  await repo().enqueue('restored', identity, pr);
  for (let i = 0; i < 3; i++) await runDurableObjectAlarm(repo());
  expect(GitHub.prototype.dispatch).toHaveBeenCalledTimes(2);
  expect((await repo().claim(id, 123)).status).toBe(403);
});

it('lets the same runner retry an interrupted transition to in_progress', async () => {
  const id = await start();
  vi.mocked(GitHub.prototype.updateCheck).mockRejectedValueOnce(new Error('interrupted'));
  expect((await repo().claim(id, 123)).status).toBe(409);
  expect((await repo().claim(id, 123)).status).toBe(200);
  expect(GitHub.prototype.dispatch).toHaveBeenCalledTimes(1);
});

it('keeps a rerun separate from the original failure on the same commit', async () => {
  const id = await start();
  await repo().claim(id, 123);
  await repo().result(id, 123, { ...result, outcome: 'invalid' });
  await runDurableObjectAlarm(repo());
  expect(GitHub.prototype.updateCheck).toHaveBeenLastCalledWith(91, 'failure', expect.any(String));
  vi.mocked(GitHub.prototype.createCheck).mockResolvedValue(92);
  vi.mocked(GitHub.prototype.dispatch).mockResolvedValue(124);
  await repo().enqueue('another', identity, { type: 'rerun', check: 91 });
  await runDurableObjectAlarm(repo());
  await runDurableObjectAlarm(repo());
  const second = vi.mocked(GitHub.prototype.dispatch).mock.calls[1][0];
  expect(second).not.toEqual(id);
  expect(await (await repo().claim(second, 124)).json()).toMatchObject({ attempt: 2 });
  expect((await repo().result(id, 123, result)).status).toBe(409);
  vi.advanceTimersByTime(21 * 60_000);
  await runDurableObjectAlarm(repo());
  expect(GitHub.prototype.updateCheck).toHaveBeenLastCalledWith(92, 'timed_out', expect.any(String));
});

it.each(['active', 'compacted', 'legacy'])('reruns only the matching suite once for a %s record', async kind => {
  const id = await start();
  await repo().claim(id, 123);
  await repo().result(id, 123, result);
  await runDurableObjectAlarm(repo());
  if (kind !== 'active') {
    vi.advanceTimersByTime(8 * 86_400_000);
    await runDurableObjectAlarm(repo());
    await runDurableObjectAlarm(repo());
    await runInDurableObject(repo(), (_, state) => {
      expect(state.storage.kv.get(id)).toBeUndefined();
      if (kind === 'legacy') {
        const key = `pr:${pr.pr}`;
        const record = state.storage.kv.get<{ head?: string }>(key)!;
        delete record.head;
        state.storage.kv.put(key, record);
      }
    });
  }

  const deliver = async (delivery: string, head: string) => {
    await repo().enqueue(delivery, identity, { type: 'suite', head });
    // Step through suite selection, the per-check retry and dispatch.
    for (let i = 0; i < 3; i++) await runDurableObjectAlarm(repo());
  };
  const dispatch = vi.mocked(GitHub.prototype.dispatch);
  const lookup = vi.mocked(GitHub.prototype.snapshot).mockClear();
  await deliver('unrelated', 'd'.repeat(40));
  expect(lookup.mock.calls).toEqual(kind === 'legacy' ? [[pr.pr]] : []);
  expect(dispatch).toHaveBeenCalledTimes(1);

  vi.mocked(GitHub.prototype.createCheck).mockResolvedValue(92);
  await deliver('suite', snapshot.head);
  await deliver('suite', snapshot.head);
  expect(dispatch).toHaveBeenCalledTimes(2);
  const second = dispatch.mock.calls[1][0];
  expect(GitHub.prototype.createCheck).toHaveBeenLastCalledWith(snapshot.head, second);
  expect(await (await repo().claim(second, 123)).json()).toMatchObject({ pr: 7, attempt: 2 });
});

it('ignores a queued suite rerun if the PR moves before the retry alarm', async () => {
  await start();
  await repo().enqueue('suite', identity, { type: 'suite', head: snapshot.head });
  await runDurableObjectAlarm(repo());
  vi.mocked(GitHub.prototype.snapshot).mockResolvedValue({ ...snapshot, head: 'd'.repeat(40) });
  await runDurableObjectAlarm(repo());
  await runDurableObjectAlarm(repo());
  expect(GitHub.prototype.updateCheck).not.toHaveBeenCalled();
  expect(GitHub.prototype.dispatch).toHaveBeenCalledTimes(1);
});

it.each(['rerun', 'close', 'revoke'])('expires completed jobs and handles %s on the latest check', async action => {
  const id = await start();
  await repo().claim(id, 123);
  await repo().result(id, 123, result);
  await runDurableObjectAlarm(repo());
  vi.advanceTimersByTime(8 * 86_400_000);
  await runDurableObjectAlarm(repo());
  await runDurableObjectAlarm(repo());
  await runInDurableObject(repo(), (_, state) => {
    expect(state.storage.kv.get(id)).toBeUndefined();
    expect(state.storage.kv.get('check:91')).toBe(7);
  });
  if (action !== 'rerun') {
    if (action === 'close') vi.mocked(GitHub.prototype.snapshot).mockResolvedValueOnce(null);
    await repo().enqueue('end', identity, action === 'close' ? pr : { type: 'revoke' });
    await runDurableObjectAlarm(repo());
  }
  vi.mocked(GitHub.prototype.createCheck).mockResolvedValue(92);
  await repo().enqueue('again', identity, { type: 'rerun', check: 91 });
  await runDurableObjectAlarm(repo());
  if (action === 'rerun') await runDurableObjectAlarm(repo());
  expect(GitHub.prototype.dispatch).toHaveBeenCalledTimes(action === 'rerun' ? 2 : 1);
  await runInDurableObject(repo(), (_, state) => {
    expect(state.storage.kv.get('check:91')).toBeUndefined();
  });
});

it.each([1, 4])('retains reruns after %i failed final check updates', async failures => {
  const dispatch = vi.mocked(GitHub.prototype.dispatch).mockRejectedValue(new Error('unavailable'));
  const update = vi.mocked(GitHub.prototype.updateCheck);
  for (let i = 0; i < failures; i++) update.mockRejectedValueOnce(new Error('offline'));
  const id = await start();
  for (let i = 0; i < 4 + Math.min(failures + 1, 4); i++) {
    vi.advanceTimersByTime(2000 * 2 ** i);
    await runDurableObjectAlarm(repo());
  }
  expect(dispatch).toHaveBeenCalledTimes(5);
  expect(update).toHaveBeenCalledTimes(Math.min(failures + 1, 4));
  expect(update).toHaveBeenLastCalledWith(91, 'action_required', expect.any(String));
  expect((await repo().claim(id, 123)).status).toBe(403);
  dispatch.mockResolvedValue(124);
  vi.mocked(GitHub.prototype.createCheck).mockResolvedValue(92);
  await repo().enqueue('retry', identity, { type: 'rerun', check: 91 });
  await runDurableObjectAlarm(repo());
  await runDurableObjectAlarm(repo());
  expect(GitHub.prototype.createCheck).toHaveBeenCalledTimes(2);
  expect(dispatch).toHaveBeenCalledTimes(6);
});

it('retries preparation when dispatch has not been sent', async () => {
  const dispatch = vi.mocked(GitHub.prototype.dispatch).mockRejectedValueOnce(new Error('token unavailable'));
  const reconcile = vi.spyOn(GitHub.prototype, 'reconcile').mockResolvedValue(456);
  const id = await start();
  vi.advanceTimersByTime(3000);
  await runDurableObjectAlarm(repo());
  expect(dispatch).toHaveBeenCalledTimes(2);
  expect(GitHub.prototype.createCheck).toHaveBeenCalledTimes(1);
  expect(reconcile).not.toHaveBeenCalled();
  expect((await repo().claim(id, 123)).status).toBe(200);
});

it('reconciles a lost response without another dispatch', async () => {
  const dispatch = vi.mocked(GitHub.prototype.dispatch).mockImplementationOnce(async (_, beforeSend) => {
    beforeSend();
    throw new Error('timeout');
  });
  vi.spyOn(GitHub.prototype, 'reconcile').mockResolvedValue(123);
  const id = await start();
  await runInDurableObject(repo(), (_instance, state) => {
    state.storage.sql.exec('UPDATE work SET due = 0 WHERE key = ?', id);
  });
  await runDurableObjectAlarm(repo());
  expect(dispatch).toHaveBeenCalledTimes(1);
  expect((await repo().claim(id, 123)).status).toBe(200);
});
