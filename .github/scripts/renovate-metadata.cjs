const { isDeepStrictEqual } = require('node:util');

const bot = 'renovate[bot]';
const sha = /^[a-f0-9]{40}$/;
const packageName = /^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/;

function metadata(before, after) {
  const base = JSON.parse(before);
  const head = JSON.parse(after);
  if (!Array.isArray(base.sources) || !Array.isArray(head.sources)
      || base.sources.length !== head.sources.length) throw new Error('Expected existing skills sources.');
  const normalized = structuredClone(head);
  const names = [];
  const seen = new Set();
  for (let i = 0; i < base.sources.length; i++) {
    const old = base.sources[i];
    const next = head.sources[i];
    if (!old || !next || typeof old !== 'object' || typeof next !== 'object') throw new Error('Invalid skill source.');
    if (old.from === 'github') {
      if (typeof old.package !== 'string' || !packageName.test(old.package)
          || seen.has(old.package.toLowerCase())) throw new Error('Invalid or ambiguous GitHub skill source.');
      seen.add(old.package.toLowerCase());
    }
    if (isDeepStrictEqual(old, next)) continue;
    if (old.from !== 'github' || next.from !== 'github' || old.package !== next.package
        || typeof old.ref !== 'string' || typeof next.ref !== 'string'
        || !old.ref.trim() || !next.ref.trim() || old.ref === next.ref) throw new Error('Only existing GitHub skill refs may change.');
    normalized.sources[i].ref = old.ref;
    names.push(old.package);
  }
  if (!names.length || !isDeepStrictEqual(base, normalized)) throw new Error('Only skill reference updates are supported.');
  return names.sort();
}

async function collect({ github, context, core }) {
  const env = process.env;
  const number = Number(env.FF_PR_NUMBER);
  const directory = env.FF_FRAGMENT_DIRECTORY;
  const { owner, repo } = context.repo;
  const repository = `${owner}/${repo}`;
  const event = context.payload.pull_request;
  if (context.eventName !== 'pull_request_target' || context.payload.action === 'closed'
      || !/^[1-9][0-9]*$/.test(env.FF_PR_NUMBER) || !Number.isSafeInteger(number)
      || !sha.test(env.FF_HEAD_SHA) || env.FF_REPOSITORY !== repository
      || !directory || !/^[A-Za-z0-9_.-]+(?:\/[A-Za-z0-9_.-]+)*$/.test(directory)
      || directory.split('/').some(part => part === '.' || part === '..')
      || event?.number !== number || event?.head?.sha !== env.FF_HEAD_SHA
      || event?.user?.login !== bot) throw new Error('Invalid Renovate event snapshot.');
  const account = (await github.rest.users.getByUsername({ username: bot })).data;
  if (account.login !== bot || account.type !== 'Bot' || account.id !== 29139614) throw new Error('Official Renovate identity required.');
  const read = async () => (await github.rest.pulls.get({ owner, repo, pull_number: number })).data;
  const validate = pr => {
    if (pr.number !== number || pr.state !== 'open' || pr.user?.login !== bot
        || pr.user?.type !== 'Bot' || pr.user?.id !== account.id
        || pr.head?.sha !== env.FF_HEAD_SHA || !sha.test(pr.base?.sha)
        || pr.head?.repo?.full_name !== repository || pr.base?.repo?.full_name !== repository
        || !Number.isSafeInteger(pr.base?.repo?.id) || pr.base.repo.id <= 0
        || pr.head.repo.id !== pr.base.repo.id || !pr.base.ref || !pr.head.ref
        || pr.head.ref === pr.base.ref) throw new Error('Expected an open official same-repository Renovate PR.');
  };
  const pr = await read();
  validate(pr);
  const files = await github.paginate(github.rest.pulls.listFiles, { owner, repo, pull_number: number, per_page: 100 });
  const fragment = `${directory}/renovate-${number}.md`;
  if (!Number.isSafeInteger(pr.changed_files) || pr.changed_files < 1 || files.length !== pr.changed_files
      || new Set(files.map(file => file.filename)).size !== files.length
      || !files.some(file => file.filename === 'skills.json' && file.status === 'modified')
      || files.some(file => !((file.filename === 'skills.json' && file.status === 'modified')
        || (file.filename === fragment && file.status === 'added')) || file.previous_filename)) throw new Error('Unsupported Renovate changed files.');
  const content = async ref => {
    const file = (await github.rest.repos.getContent({ owner, repo, path: 'skills.json', ref })).data;
    if (file.type !== 'file' || file.encoding !== 'base64' || typeof file.content !== 'string'
        || !Number.isSafeInteger(file.size) || file.size <= 0 || file.size > 1048576) throw new Error('Complete skills.json data required.');
    const bytes = Buffer.from(file.content.replace(/\s/g, ''), 'base64');
    if (bytes.length !== file.size || bytes.toString('base64') !== file.content.replace(/\s/g, '')) throw new Error('Incomplete skills.json data.');
    return new TextDecoder('utf-8', { fatal: true }).decode(bytes);
  };
  const names = metadata(await content(pr.base.sha), await content(pr.head.sha));
  const latest = await read();
  validate(latest);
  if (latest.base.sha !== pr.base.sha || latest.base.ref !== pr.base.ref || latest.head.ref !== pr.head.ref) throw new Error('Renovate snapshot moved.');
  core.setOutput('dependency-names', names.join(','));
  core.setOutput('dependency-type', 'direct:development');
  core.setOutput('package-ecosystem', 'github-skills');
}

module.exports = { collect, metadata };
