export type Target = {
  installation: number;
  repositoryId: number;
  repository: string;
  branch: string;
  settings: Record<string, string>;
};

// Keep the trusted check options in the same order for every policy snapshot.
const defaults = {
  'fragment-directory': '.changelog',
  'changelog-file': 'CHANGELOG.md',
  locale: 'en',
  'tag-prefix': 'v',
  source: 'auto',
  'generated-files': '[]',
  'resolve-pull-requests': 'true',
  'managed-branch': 'changelog/version',
  'automation-actor': 'github-actions[bot]',
  'waiver-label': 'changelog-not-required',
  'maintenance-label': 'changelog-maintenance',
};

function ensure(condition: boolean): asserts condition {
  if (!condition) throw new Error('Invalid REPOSITORIES configuration');
}

function parse(value: string): unknown {
  try {
    return JSON.parse(value);
  } catch {
    // SyntaxError may include the original secret.
    throw new Error('Invalid REPOSITORIES configuration');
  }
}

function record(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function text(value: unknown): value is string {
  return typeof value === 'string' && value.length > 0 && value.trim() === value && !/[\x00-\x1f\x7f]/.test(value);
}

function path(value: unknown): value is string {
  return text(value) && !/[\\:]/.test(value) && value.split('/').every(
    part => !['', '.', '..', '.git'].includes(part.toLowerCase()),
  );
}

function branch(value: unknown): value is string {
  return text(value) && /^[a-zA-Z0-9_][a-zA-Z0-9_./-]*$/.test(value) && !value.includes('..')
    && value.split('/').every(part => part !== '' && !part.startsWith('.') && !part.endsWith('.') && !part.endsWith('.lock'));
}

function options(input: unknown = {}): Target['settings'] {
  ensure(record(input));
  for (const [key, value] of Object.entries(input)) {
    ensure(Object.hasOwn(defaults, key) && (text(value) || (key === 'tag-prefix' && value === '')));
  }
  const settings = { ...defaults, ...input };
  const directory = settings['fragment-directory'];
  const history = settings['changelog-file'];
  const files = parse(settings['generated-files']);
  ensure(path(directory) && path(history) && directory !== history && !history.startsWith(`${directory}/`));
  ensure(Array.isArray(files) && new Set(files).size === files.length && files.every(file =>
    path(file) && file !== history && file !== directory && !file.startsWith(`${directory}/`),
  ));
  settings['generated-files'] = JSON.stringify(files);
  ensure(['en', 'pt-BR'].includes(settings.locale) && ['auto', 'github', 'tags'].includes(settings.source));
  ensure(['true', 'false'].includes(settings['resolve-pull-requests']));
  ensure(branch(settings['managed-branch']));
  const prefix = settings['tag-prefix'];
  ensure(prefix === '' || (/^[A-Za-z0-9]/.test(prefix) && branch(`${prefix}1.0.0`)));
  ensure(/^[a-zA-Z0-9-]+\[bot\]$/.test(settings['automation-actor']));
  ensure(settings['waiver-label'].toLowerCase() !== settings['maintenance-label'].toLowerCase());
  return settings;
}

export function targets(env: Pick<Env, 'REPOSITORIES'>): Target[] {
  const entries = parse(env.REPOSITORIES);
  ensure(Array.isArray(entries));
  const ids = new Set<number>();
  const names = new Set<string>();
  return entries.map((entry: unknown) => {
    ensure(record(entry) && Object.keys(entry).every(key =>
      ['installation', 'repositoryId', 'repository', 'branch', 'settings'].includes(key),
    ));
    const { installation, repositoryId, repository } = entry;
    ensure(typeof installation === 'number' && Number.isSafeInteger(installation) && installation > 0);
    ensure(typeof repositoryId === 'number' && Number.isSafeInteger(repositoryId) && repositoryId > 0);
    ensure(text(repository) && /^[a-zA-Z0-9-]+\/(?!\.{1,2}$)[a-zA-Z0-9_.-]+$/.test(repository));
    ensure(!ids.has(repositoryId) && !names.has(repository.toLowerCase()));
    ids.add(repositoryId);
    names.add(repository.toLowerCase());
    const settings = options(entry.settings);
    ensure(branch(entry.branch) && entry.branch !== settings['managed-branch']);
    return { installation, repositoryId, repository, branch: entry.branch, settings };
  });
}
