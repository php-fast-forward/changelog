import { createRemoteJWKSet, jwtVerify } from 'jose';

export type JobResult = {
  head: string;
  base: string;
  attempt: number;
  outcome: 'valid' | 'invalid' | 'error';
  fragments?: number;
};

const issuer = 'https://token.actions.githubusercontent.com';
const keys = createRemoteJWKSet(new URL(`${issuer}/.well-known/jwks`));
const repository = 'php-fast-forward/changelog';
const workflow = `${repository}/.github/workflows/repository-app-check.yml@refs/heads/main`;
const sha = /^[0-9a-f]{40}$/;
const decimal = /^[1-9][0-9]*$/;

async function verifiedRun(authorization: string | null, env: Env): Promise<number | null> {
  if (!authorization?.startsWith('Bearer ') || !env.APP_URL || !env.APP_URL.startsWith('https://')
    || new URL(env.APP_URL).origin !== env.APP_URL || !sha.test(env.EXECUTOR_SHA)
    || !decimal.test(env.DISPATCH_ACTOR_ID) || !decimal.test(env.EXECUTOR_REPOSITORY_ID)) return null;

  const { payload } = await jwtVerify(authorization.slice(7), keys, {
    issuer, audience: env.APP_URL, algorithms: ['RS256'], requiredClaims: ['exp', 'iat', 'sub'],
  });
  if (payload.repository !== repository || payload.repository_id !== env.EXECUTOR_REPOSITORY_ID
    || payload.workflow_ref !== workflow || payload.workflow_sha !== env.EXECUTOR_SHA
    || payload.sha !== env.EXECUTOR_SHA || payload.ref !== 'refs/heads/main'
    || payload.event_name !== 'workflow_dispatch' || payload.actor_id !== env.DISPATCH_ACTOR_ID
    || payload.run_attempt !== '1' || typeof payload.run_id !== 'string' || !decimal.test(payload.run_id)) return null;

  const run = Number(payload.run_id);
  return Number.isSafeInteger(run) ? run : null;
}

function isResult(data: Record<string, unknown>): data is JobResult {
  return typeof data.head === 'string' && sha.test(data.head)
    && typeof data.base === 'string' && sha.test(data.base)
    && typeof data.attempt === 'number' && Number.isSafeInteger(data.attempt) && data.attempt > 0
    && (data.outcome === 'valid' || data.outcome === 'invalid' || data.outcome === 'error')
    && (data.fragments === undefined || (typeof data.fragments === 'number'
      && Number.isSafeInteger(data.fragments) && data.fragments >= 0))
    && Object.keys(data).every(key => ['head', 'base', 'attempt', 'outcome', 'fragments'].includes(key));
}

export async function executor(headers: Headers, raw: string, env: Env, jobId: string, action: string): Promise<Response> {
  const run = await verifiedRun(headers.get('authorization'), env).catch(() => null);
  if (!run) return new Response(null, { status: 401 });

  let data, object;
  try {
    data = JSON.parse(raw);
    if (!data || typeof data !== 'object' || Array.isArray(data)) return new Response(null, { status: 400 });
    object = env.REPOSITORY_JOBS.idFromString(jobId.slice(0, 64));
  } catch {
    return new Response(null, { status: 400 });
  }
  const jobs = env.REPOSITORY_JOBS.get(object);
  if (action === 'claim' && Object.keys(data).length === 0) return jobs.claim(jobId, run);
  if (action === 'result' && isResult(data)) return jobs.result(jobId, run, data);
  return new Response(null, { status: 400 });
}
