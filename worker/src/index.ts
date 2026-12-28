import { executor } from './executor';
import { webhook } from './webhooks';

export { RepositoryJobs } from './repository-jobs';

async function readBody(request: Request, limit: number): Promise<string> {
  const reader = request.body?.getReader();
  if (!reader) throw new Response(null, { status: 400 });
  const decoder = new TextDecoder('utf-8', { fatal: true, ignoreBOM: true });
  let raw = '';
  for (;;) {
    const { value, done } = await reader.read();
    if (done) return raw + decoder.decode();
    limit -= value.byteLength;
    if (limit < 0) {
      await reader.cancel();
      throw new Response(null, { status: 413 });
    }
    raw += decoder.decode(value, { stream: true });
  }
}

export default {
  async fetch(request: Request, env: Env): Promise<Response> {
    const path = new URL(request.url).pathname;
    const job = /^\/jobs\/([a-f0-9]{64}\.[a-f0-9]{32})\/(claim|result)$/.exec(path);
    if (!job && path !== '/github/webhooks') return new Response(null, { status: 404 });
    if (request.method !== 'POST') return new Response(null, { status: 405, headers: { Allow: 'POST' } });
    if (request.headers.get('content-type')?.split(';')[0]?.trim().toLowerCase() !== 'application/json') {
      return new Response(null, { status: 415 });
    }

    let raw: string;
    try {
      raw = await readBody(request, job ? 4096 : 1024 * 1024);
    } catch (error) {
      return error instanceof Response ? error : new Response(null, { status: 400 });
    }
    try {
      if (job) return await executor(request.headers, raw, env, job[1]!, job[2]!);
      return await webhook(request.headers, raw, env);
    } catch {
      // Acknowledge only persisted work. Never send credentials or provider errors to callers.
      return new Response(null, { status: 503 });
    }
  },
} satisfies ExportedHandler<Env>;
