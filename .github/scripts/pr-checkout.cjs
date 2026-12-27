const paths = '/.changelog\n/CHANGELOG.md';
const sha = /^[a-f0-9]{40}$/;

// The caller always keeps full Git history. An empty pattern selects a full checkout.
async function checkoutPaths({ github, context, env = process.env }) {
  if (env.FF_FRAGMENT_DIRECTORY !== '.changelog' || env.FF_CHANGELOG_FILE !== 'CHANGELOG.md'
      || env.FF_REPOSITORY !== `${context.repo.owner}/${context.repo.repo}`) return '';

  // Dependabot reads the immutable base and writes through the API, with no local diff.
  if (env.FF_OPERATION === 'dependabot') return paths;
  if (env.FF_GENERATED_FILES !== '[]' || !sha.test(env.FF_BASE) || !sha.test(env.FF_HEAD)
      || !context.payload.pull_request || context.payload.pull_request.head.ref === env.FF_MANAGED_BRANCH) return '';

  try {
    const { data } = await github.rest.repos.compareCommitsWithBasehead({
      ...context.repo, basehead: `${env.FF_BASE}...${env.FF_HEAD}`, page: 1, per_page: 1,
    });
    // GitHub caps the file list at 300. Renames and inherited notes can need old blobs
    // after checkout discards its credentials, so only use a proven simple delta.
    if (data.merge_base_commit?.sha !== env.FF_BASE || !Array.isArray(data.files)
        || !data.files.length || data.files.length >= 300) return '';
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
