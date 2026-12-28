import { Webhooks } from '@octokit/webhooks';
import { targets } from './settings';

export type JobEvent =
  | { type: 'pr'; pr: number }
  | { type: 'push' }
  | { type: 'rerun'; check: number }
  | { type: 'suite'; head: string }
  | { type: 'revoke' };

type Payload = {
  action?: string;
  installation?: { id?: number };
  repository?: { id?: number };
  repositories_removed?: { id: number }[];
  repositories_added?: { id: number }[];
  number?: number;
  ref?: string;
  check_run?: { id: number; app: { id: number } };
  check_suite?: { head_sha: string; app: { id: number } };
};

const pullActions = new Set(['opened', 'reopened', 'synchronize', 'edited', 'labeled', 'unlabeled', 'closed']);
const empty = (status: number) => new Response(null, { status });

function id(value: unknown): value is number {
  return typeof value === 'number' && Number.isSafeInteger(value) && value > 0;
}

export async function webhook(headers: Headers, raw: string, env: Env): Promise<Response> {
  const signature = headers.get('x-hub-signature-256');
  if (!signature || !/^sha256=[0-9a-f]{64}$/.test(signature) || !raw || !env.WEBHOOK_SECRET) return empty(401);
  if (!await new Webhooks({ secret: env.WEBHOOK_SECRET }).verify(raw, signature)) return empty(401);

  const delivery = headers.get('x-github-delivery');
  const name = headers.get('x-github-event');
  const payload = parsePayload(raw);
  if (!delivery || !/^[\w-]{1,128}$/.test(delivery) || !name || !payload) return empty(400);
  if (name === 'ping') return empty(200);
  if (!['pull_request', 'push', 'check_run', 'check_suite', 'installation', 'installation_repositories'].includes(name)) return empty(204);

  const installation = payload.installation?.id;
  if (!id(installation)) return empty(400);
  const allowed = targets(env).filter(t => t.installation === installation);
  const enqueue = (repositoryId: number, event: JobEvent) => env.REPOSITORY_JOBS
    .getByName(`${installation}:${repositoryId}`)
    .enqueue(delivery, { installation, repositoryId }, event);

  const action = payload.action ?? '';
  if (name !== 'push' && (!action || typeof action !== 'string')) return empty(400);
  if (name === 'installation' || name === 'installation_repositories') {
    const event = installationChange(name, action, payload);
    if (!event) return empty(204);
    if (event === 'invalid') return empty(400);
    const affected = allowed.filter(t => !event.ids || event.ids.has(t.repositoryId));
    await Promise.all(affected.map(t => enqueue(t.repositoryId, { type: event.type })));
    return empty(affected.length ? 202 : 204);
  }

  const repositoryId = payload.repository?.id;
  if (!id(repositoryId)) return empty(400);
  const target = allowed.find(t => t.repositoryId === repositoryId);
  if (!target) return empty(204);
  if (name === 'pull_request') {
    if (!pullActions.has(action)) return empty(204);
    if (!id(payload.number)) return empty(400);
    await enqueue(repositoryId, { type: 'pr', pr: payload.number });
  } else if (name === 'push') {
    if (typeof payload.ref !== 'string') return empty(400);
    if (payload.ref !== `refs/heads/${target.branch}`) return empty(204);
    await enqueue(repositoryId, { type: 'push' });
  } else {
    if (action !== 'rerequested') return empty(204);
    const app = name === 'check_suite' ? payload.check_suite?.app : payload.check_run?.app;
    if (!id(app?.id)) return empty(400);
    if (String(app.id) !== env.APP_ID) return empty(204);
    if (name === 'check_suite') {
      const head = payload.check_suite?.head_sha;
      if (typeof head !== 'string' || !/^[0-9a-f]{40}$/.test(head)) return empty(400);
      await enqueue(repositoryId, { type: 'suite', head });
    } else {
      const check = payload.check_run?.id;
      if (!id(check)) return empty(400);
      await enqueue(repositoryId, { type: 'rerun', check });
    }
  }
  return empty(202);
}

function installationChange(name: string, action: string, payload: Payload):
  { type: 'revoke' | 'push'; ids?: Set<number> } | 'invalid' | undefined {
  if (name === 'installation') {
    if (action === 'deleted' || action === 'suspend') return { type: 'revoke' };
    if (action === 'unsuspend') return { type: 'push' };
    return;
  }
  if (action !== 'removed' && action !== 'added') return;
  const removed = action === 'removed';
  const repos = removed ? payload.repositories_removed : payload.repositories_added;
  if (!Array.isArray(repos) || !repos.every(repo => id(repo?.id))) return 'invalid';
  // GitHub sends an empty removal list when access changes from all to selected.
  if (removed && !repos.length) return { type: 'revoke' };
  return { type: removed ? 'revoke' : 'push', ids: new Set(repos.map(repo => repo.id)) };
}

function parsePayload(raw: string): Payload | undefined {
  try {
    const payload = JSON.parse(raw);
    if (payload && typeof payload === 'object' && !Array.isArray(payload)) return payload;
  } catch {
    return undefined;
  }
}
