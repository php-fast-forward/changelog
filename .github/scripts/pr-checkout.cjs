const paths = '/.changelog\n/CHANGELOG.md';
const sha = /^[a-f0-9]{40}$/;

// The caller always keeps full Git history. An empty pattern selects a full checkout.
async function checkoutPaths({ github, context, env = process.env }) {
  if (env.FF_FRAGMENT_DIRECTORY !== '.changelog' || env.FF_CHANGELOG_FILE !== 'CHANGELOG.md'
      || env.FF_REPOSITORY !== `${context.repo.owner}/${context.repo.repo}`) return '';

  // Dependabot reads the immutable base and writes through the API, with no local diff.
  if (env.FF_OPERATION === 'dependabot') return paths;
  if (env.FF_GENERATED_FILES !== '[]') return '';
  if (env.FF_OPERATION === 'version' || env.FF_OPERATION === 'publish') {
    return env.FF_WORKING_DIRECTORY === '.' && env.FF_TEMPLATE === 'keep-a-changelog'
      && env.FF_BASE_REF === 'HEAD' && env.FF_SOURCE === 'tags' ? paths : '';
  }
  if (!sha.test(env.FF_BASE) || !sha.test(env.FF_HEAD)) return '';
  const generated = env.FF_OPERATION === 'pr-status' && env.FF_VERSION_HEAD === 'true'
    && !context.payload.pull_request && ['push', 'workflow_dispatch'].includes(context.eventName);
  if (!generated && (!context.payload.pull_request
      || context.payload.pull_request.head.ref === env.FF_MANAGED_BRANCH)) return '';

  try {
    const { data } = await github.rest.repos.compareCommitsWithBasehead({
      ...context.repo, basehead: `${env.FF_BASE}...${env.FF_HEAD}`, page: 1, per_page: 1,
    });
    // GitHub caps the file list at 300. Renames and inherited notes can need old blobs
    // after checkout discards its credentials, so only use a proven simple delta.
    if (data.merge_base_commit?.sha !== env.FF_BASE || !Array.isArray(data.files)
        || !data.files.length || data.files.length >= 300) return '';
    // Only updates of an existing changelog can avoid rename detection against
    // deleted notes. The PHAR still checks ownership and the signed transaction.
    if (generated) {
      const history = data.files.filter(file => file.filename === 'CHANGELOG.md');
      return history.length === 1 && history[0].status === 'modified'
        && data.files.every(file => !file.previous_filename && (file === history[0]
          || (file.status === 'removed' && /^\.changelog\/[a-z0-9]+(?:-[a-z0-9]+)*\.md$/.test(file.filename))))
        ? paths : '';
    }
    for (const file of data.files) {
      if (!file.filename || file.previous_filename || !['added', 'modified'].includes(file.status)
          || file.filename === 'CHANGELOG.md' || file.filename === '.changelog'
          || (file.filename.startsWith('.changelog/') && file.status !== 'added'
              && file.filename !== '.changelog/AGENTS.md')) return '';
    }
    return paths;
  } catch {
    return '';
  }
}

module.exports = { checkoutPaths };
