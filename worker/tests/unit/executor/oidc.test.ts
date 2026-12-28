import { exportJWK, generateKeyPair, SignJWT } from 'jose';
import { afterAll, afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { executor } from '../../../src/executor';

const issuer = 'https://token.actions.githubusercontent.com';
const origin = 'https://worker.example';
const repository = 'php-fast-forward/changelog';
const sha = 'a'.repeat(40);
const job = `${'b'.repeat(64)}.${'c'.repeat(32)}`;
const claims = {
  iss: issuer, aud: origin, sub: `repo:${repository}:ref:refs/heads/main`, repository,
  actor_id: '12', repository_id: '34', run_id: '56', run_attempt: '1', event_name: 'workflow_dispatch',
  sha, ref: 'refs/heads/main', workflow_sha: sha,
  workflow_ref: `${repository}/.github/workflows/repository-app-check.yml@refs/heads/main`,
};
const result = { head: '1'.repeat(40), base: '2'.repeat(40), attempt: 2, outcome: 'valid', fragments: 1 };
const jobs = {
  claim: vi.fn(() => new Response(null, { status: 200 })),
  result: vi.fn(() => new Response(null, { status: 204 })),
};
const env = {
  APP_URL: origin, EXECUTOR_SHA: sha, EXECUTOR_REPOSITORY_ID: '34', DISPATCH_ACTOR_ID: '12',
  REPOSITORY_JOBS: { idFromString: vi.fn(id => id), get: vi.fn(() => jobs) },
} as unknown as Env;

let key: CryptoKey;
beforeAll(async () => {
  const pair = await generateKeyPair('RS256');
  key = pair.privateKey;
  const jwk = { ...await exportJWK(pair.publicKey), kid: 'test', alg: 'RS256' };
  vi.stubGlobal('fetch', async (url: string | URL) => {
    expect(String(url)).toBe(`${issuer}/.well-known/jwks`);
    return Response.json({ keys: [jwk] });
  });
});
afterAll(() => vi.unstubAllGlobals());
beforeEach(() => {
  vi.clearAllMocks();
  vi.useFakeTimers({ toFake: ['Date'] });
  vi.setSystemTime(new Date('2026-01-01T00:00:00Z'));
});
afterEach(() => vi.useRealTimers());

async function auth(overrides = {}, signingKey = key, expires: string | number = '2m') {
  const token = await new SignJWT({ ...claims, ...overrides }).setProtectedHeader({ alg: 'RS256', kid: 'test' })
    .setIssuedAt().setExpirationTime(expires).sign(signingKey);
  return new Headers({ authorization: `Bearer ${token}` });
}

describe('GitHub Actions job authentication', () => {
  it('routes only the verified run to the object encoded in the handle', async () => {
    const headers = await auth();
    expect((await executor(headers, '{}', env, job, 'claim')).status).toBe(200);
    expect(env.REPOSITORY_JOBS.idFromString).toHaveBeenCalledWith(job.slice(0, 64));
    expect(jobs.claim).toHaveBeenCalledWith(job, 56);
    expect((await executor(headers, JSON.stringify(result), env, job, 'result')).status).toBe(204);
    expect(jobs.result).toHaveBeenCalledWith(job, 56, result);
  });

  it.each([
    { iss: 'https://other.example' }, { aud: 'https://other.example' }, { actor_id: '99' },
    { repository_id: '37' }, { repository: 'other/example' }, { sha: 'f'.repeat(40) },
    { workflow_sha: 'f'.repeat(40) }, { workflow_ref: 'other' }, { ref: 'refs/heads/topic' },
    { event_name: 'pull_request' }, { run_attempt: '2' }, { run_id: '1e5' }, { run_id: '9007199254740992' },
  ])('rejects a mismatched claim %j before resolving the object', async mismatch => {
    expect((await executor(await auth(mismatch), '{}', env, job, 'claim')).status).toBe(401);
    expect(env.REPOSITORY_JOBS.get).not.toHaveBeenCalled();
  });

  it('rejects missing or expired credentials and signatures from an unrelated key', async () => {
    const other = await generateKeyPair('RS256');
    for (const headers of [new Headers(), await auth({}, key, 1), await auth({}, other.privateKey)]) {
      expect((await executor(headers, '{}', env, job, 'claim')).status).toBe(401);
    }
    expect(env.REPOSITORY_JOBS.get).not.toHaveBeenCalled();
  });

  it('refuses extra fields and malformed results even from an authenticated run', async () => {
    const headers = await auth();
    expect((await executor(headers, '{"target":42}', env, job, 'claim')).status).toBe(400);
    for (const fields of [{ outcome: 'ok' }, { attempt: 0 }, { head: 'HEAD' }, { text: 'unexpected' }, { fragments: -1 }]) {
      const body = JSON.stringify({ ...result, ...fields });
      expect((await executor(headers, body, env, job, 'result')).status).toBe(400);
    }
    expect(jobs.claim).not.toHaveBeenCalled();
    expect(jobs.result).not.toHaveBeenCalled();
  });
});
