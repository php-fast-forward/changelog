import { DurableObject } from 'cloudflare:workers';
import type { JobResult } from './executor';
import { GitHub, GitHubError } from './github';
import { targets, type Target } from './settings';
import type { JobEvent } from './webhooks';

const deadline = 20 * 60_000;
const retention = 7 * 86_400_000;
type Identity = Pick<Target, 'installation' | 'repositoryId'>;
type Snapshot = NonNullable<Awaited<ReturnType<GitHub['snapshot']>>>;
type Job = {
  id: string;
  pr: number;
  head: string;
  base: string;
  revision: string;
  attempt: number;
  expires: number;
  check?: number;
  dispatched?: boolean;
  run?: number;
  claimed?: boolean;
  result?: JobResult;
  closed?: boolean;
};
type Current = string | (Required<Pick<Job, 'check' | 'attempt' | 'revision'>> & { closed: true; head?: string });
type Work = JobEvent | { type: 'job'; id: string } | { type: 'rerun'; check: number; head: string };
type Task = { key: string; body: string; tries: number; due: number };

/** One SQLite-backed object per installation and repository. Only the alarm dispatches jobs. */
export class RepositoryJobs extends DurableObject<Env> {
  private readonly sql = this.ctx.storage.sql;
  private readonly kv = this.ctx.storage.kv;

  constructor(ctx: DurableObjectState, env: Env) {
    super(ctx, env);
    this.sql.exec(`CREATE TABLE IF NOT EXISTS work (
      key TEXT PRIMARY KEY, body TEXT, due INTEGER, tries INTEGER DEFAULT 0
    )`);
    this.sql.exec('CREATE INDEX IF NOT EXISTS due ON work(due)');
  }

  private target(): Target | undefined {
    const id = this.kv.get<Identity>('target');
    return targets(this.env).find(t => t.installation === id?.installation && t.repositoryId === id.repositoryId);
  }

  private schedule(key: string, work: Work, due = Date.now()) {
    this.sql.exec('INSERT OR IGNORE INTO work(key,body,due) VALUES (?,?,?)', key, JSON.stringify(work), due);
  }

  private async arm() {
    const next = this.sql.exec<{due: number}>('SELECT due FROM work ORDER BY due LIMIT 1').toArray()[0];
    if (next) await this.ctx.storage.setAlarm(next.due);
    else await this.ctx.storage.deleteAlarm();
  }

  async enqueue(delivery: string, target: Identity, event: JobEvent): Promise<void> {
    const expected = this.env.REPOSITORY_JOBS.idFromName(`${target.installation}:${target.repositoryId}`);
    if (!this.ctx.id.equals(expected)) throw new Error('Mismatched repository');
    this.kv.put('target', target);
    const key = `event:${delivery}`;
    this.schedule(key, event);
    if (event.type === 'revoke' && this.sql.exec('SELECT changes() AS inserted').one().inserted) {
      this.kv.put('revoking', key);
    }
    await this.arm();
  }

  private async revision(target: Target, snapshot: Snapshot): Promise<string> {
    const input = JSON.stringify([target, snapshot, this.env.EXECUTOR_SHA]);
    const bytes = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(input));
    return Array.from(new Uint8Array(bytes), b => b.toString(16).padStart(2, '0')).join('');
  }

  private async close(api: GitHub, job: Job, status: Parameters<GitHub['updateCheck']>[1], summary: string) {
    if (job.check) await api.updateCheck(job.check, status, summary);
    job.closed = true;
    this.kv.put(job.id, job);
    this.sql.exec('UPDATE work SET body = NULL, due = ? WHERE key = ?', Date.now() + retention, job.id);
  }

  private async refresh(api: GitHub, target: Target, pr: number, retry?: { check: number; head?: string }) {
    const previous = this.kv.get<Current>(`pr:${pr}`);
    const prior = typeof previous === 'string' ? this.kv.get<Job>(previous) : previous;
    if (retry && prior?.check !== retry.check) return;
    const snapshot = await api.snapshot(pr);
    if (retry?.head && snapshot?.head !== retry.head) return;
    const eligible = snapshot && snapshot.branch === target.branch;
    const revision = eligible ? await this.revision(target, snapshot) : '';
    if (prior && !retry && prior.revision === revision && (!prior.closed || prior.check)) return;
    if (prior && !prior.closed) await this.close(api, prior, 'cancelled', 'The pull request changed.');
    if (prior?.check) this.kv.delete(`check:${prior.check}`);
    if (!eligible) {
      this.kv.delete(`pr:${pr}`);
      return;
    }
    const id = `${this.ctx.id}.${crypto.randomUUID().replaceAll('-', '')}`;
    const job: Job = { id, pr, head: snapshot.head, base: snapshot.base, revision,
      attempt: (prior?.attempt ?? 0) + 1, expires: Date.now() + deadline };
    this.kv.put(id, job);
    this.kv.put(`pr:${pr}`, id);
    this.schedule(id, { type: 'job', id });
  }

  private async processJob(api: GitHub, target: Target, job: Job) {
    if (Date.now() >= job.expires) return this.close(api, job, 'timed_out', 'Validation timed out. Request a rerun.');
    const current = await api.snapshot(job.pr);
    if (!current || await this.revision(target, current) !== job.revision) {
      return this.refresh(api, target, job.pr);
    }
    if (job.result) {
      switch (job.result.outcome) {
        case 'valid': return this.close(api, job, 'success', 'Changelog validation passed.');
        case 'invalid': return this.close(api, job, 'failure', 'Check the contribution with github check. Add or correct the required fragment.');
        case 'error': return this.close(api, job, 'action_required', 'The validator could not complete. Review the central run.');
      }
    }
    if (!job.check) {
      job.check = await api.createCheck(job.head, job.id);
      this.kv.put(job.id, job);
      this.kv.put(`check:${job.check}`, job.pr);
    }
    // Record intent first. After a lost response, only reconcile the original dispatch.
    if (job.dispatched) {
      const run = await api.reconcile(job.id);
      if (!run) throw new Error('Dispatch unconfirmed');
      job.run = run;
    } else {
      job.run = await api.dispatch(job.id, () => {
        job.dispatched = true;
        this.kv.put(job.id, job);
      });
    }
    this.kv.put(job.id, job);
    this.sql.exec('UPDATE work SET due = ?, tries = 0 WHERE key = ?', job.expires, job.id);
  }

  private async process(task: Task, event: Work, target: Target) {
    const api = new GitHub(this.env, target);
    switch (event.type) {
      case 'job': {
        const job = this.kv.get<Job>(event.id);
        if (!job) return;
        // A closed job still queued for work only needs its final check update.
        if (job.closed) await this.close(api, job, 'action_required', 'Unable to complete validation. Request a rerun.');
        else await this.processJob(api, target, job);
        return;
      }
      case 'pr': await this.refresh(api, target, event.pr); break;
      case 'suite':
        for (const [key, current] of this.kv.list<Current>({prefix: 'pr:'})) {
          const prior = typeof current === 'string' ? this.kv.get<Job>(current) : current;
          if (!prior?.check) continue;
          // Only records compacted before we retained the head need a live lookup.
          const head = prior.head ?? (await api.snapshot(Number(key.slice(3))))?.head;
          if (head === event.head) {
            this.schedule(`${task.key}:${prior.check}`, { type: 'rerun', check: prior.check, head });
          }
        }
        break;
      case 'rerun': {
        const pr = this.kv.get<number>(`check:${event.check}`);
        if (pr) await this.refresh(api, target, pr, event);
        break;
      }
      case 'push':
        for (const pr of await api.openPulls(target.branch)) this.schedule(`${task.key}:${pr}`, { type: 'pr', pr });
        break;
      case 'revoke':
        for (const [key, current] of this.kv.list<Current>({prefix: 'pr:'})) {
          this.kv.delete(key);
          if (typeof current === 'string') this.forget(current);
          else this.kv.delete(`check:${current.check}`);
        }
        this.sql.exec(`UPDATE work SET body = NULL, due = ? WHERE body IS NOT NULL
          AND rowid <= (SELECT rowid FROM work WHERE key = ?)`, Date.now() + retention, task.key);
        if (this.kv.get('revoking') === task.key) this.kv.delete('revoking');
        break;
    }
    this.sql.exec('UPDATE work SET body = NULL, due = ? WHERE key = ?', Date.now() + retention, task.key);
  }

  private forget(key: string) {
    const job = this.kv.get<Job>(key);
    if (job) {
      if (this.kv.get(`pr:${job.pr}`) === key) this.kv.delete(`pr:${job.pr}`);
      if (job.check) this.kv.delete(`check:${job.check}`);
      this.kv.delete(key);
    }
    this.sql.exec('DELETE FROM work WHERE key = ?', key);
  }

  async alarm(): Promise<void> {
    const task = this.sql.exec<Task>('SELECT * FROM work WHERE due <= ? ORDER BY due, rowid LIMIT 1', Date.now()).toArray()[0];
    if (!task) return this.arm();
    // Leave a recovery alarm while waiting for GitHub. No network operation runs in a storage transaction.
    await this.ctx.storage.setAlarm(Date.now() + 60_000);
    try {
      const target = this.target();
      if (!target || (this.kv.get('revoking') && this.kv.get('revoking') !== task.key)) {
        this.forget(task.key);
      } else if (!task.body) {
        // Keep only the latest check's rerun route until the PR closes or changes.
        const job = this.kv.get<Job>(task.key);
        if (job?.closed && job.check && this.kv.get(`pr:${job.pr}`) === job.id) {
          this.kv.put(`pr:${job.pr}`, {
            check: job.check, head: job.head, attempt: job.attempt, revision: job.revision, closed: true,
          } satisfies Current);
          this.kv.delete(job.id);
        }
        this.forget(task.key);
      } else await this.process(task, JSON.parse(task.body), target);
    } catch (error) {
      const delay = Math.max(2000 * 2 ** task.tries, error instanceof GitHubError ? error.retryAfter : 0);
      console.warn('Job processing failed', task.key, task.tries, error instanceof GitHubError ? error.status : 'internal');
      if (task.tries >= 4) {
        const job = this.kv.get<Job>(task.key);
        if (!job?.check) return this.forget(task.key);
        // Reject late callbacks and keep the rerun route even if GitHub stays unavailable.
        job.closed = true;
        this.kv.put(job.id, job);
        if (task.tries >= 8) {
          console.warn('Check update unavailable', task.key);
          this.sql.exec('UPDATE work SET body = NULL, due = ? WHERE key = ?', Date.now() + retention, job.id);
          return;
        }
      }
      this.sql.exec('UPDATE work SET due = ?, tries = tries + 1 WHERE key = ?', Date.now() + delay, task.key);
    } finally {
      await this.arm();
    }
  }

  async claim(id: string, run: number): Promise<Response> {
    const job = this.kv.get<Job>(id);
    const target = this.target();
    if (!target || this.kv.get('revoking') || !job || job.closed || job.claimed || job.expires <= Date.now()) return new Response(null, {status: 403});
    if (!job.run) return new Response(null, {status: 409});
    if (job.run !== run) return new Response(null, {status: 403});
    const api = new GitHub(this.env, target);
    const snapshot = await api.snapshot(job.pr);
    if (!snapshot || await this.revision(target, snapshot) !== job.revision) return new Response(null, {status: 403});
    const token = await api.readToken();
    const active = this.kv.get<Job>(id);
    if (!active || active.closed || active.claimed || active.expires <= Date.now()) return new Response(null, {status: 403});
    active.claimed = true;
    this.kv.put(id, active);
    try {
      await api.updateCheck(job.check!, 'in_progress', 'Validating changelog fragments.');
    } catch {
      const pending = this.kv.get<Job>(id);
      if (pending && !pending.closed && !pending.result) this.kv.put(id, { ...pending, claimed: false });
      return new Response(null, {status: 409});
    }
    const confirmed = this.kv.get<Job>(id);
    if (this.kv.get('revoking') || !confirmed || confirmed.closed || confirmed.expires <= Date.now()) {
      return new Response(null, {status: 403});
    }
    return Response.json({repository: target.repository, pr: job.pr, head: job.head, base: job.base,
      attempt: job.attempt, settings: target.settings, token}, {headers: {'Cache-Control': 'no-store'}});
  }

  async result(id: string, run: number, result: JobResult): Promise<Response> {
    const job = this.kv.get<Job>(id);
    if (!job?.claimed || job.run !== run || job.attempt !== result.attempt || job.head !== result.head || job.base !== result.base) {
      return new Response(null, {status: 403});
    }
    if (job.result?.outcome === result.outcome) return new Response(null, {status: 204});
    if (job.result || job.closed || job.expires <= Date.now()) return new Response(null, {status: 409});
    job.result = result;
    this.kv.put(id, job);
    this.sql.exec('UPDATE work SET due = ? WHERE key = ?', Date.now(), id);
    await this.arm();
    return new Response(null, {status: 202});
  }
}
