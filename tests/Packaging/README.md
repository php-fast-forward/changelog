# Composer packaging checks

Composer exposes the compiled PHP archive (PHAR) at `dist/changelog` through
`vendor/bin/changelog`. The six public composite Actions run the same file.
To use the PHP service classes, [work from a development checkout](../../docs/adoption.md#development-only-php-services).

## Run the checks

From the repository root, run the PHPUnit `packaging` suite with
`vendor/bin/phpunit --testsuite packaging` or the Composer commands below.
The suite tests local and global Composer installations in disposable projects.
Use PHP `^8.3` with Phar and zlib, Composer 2, Git, tar and RTK on `PATH`.

```sh
composer test:packaging
CHANGELOG_PACKAGING_DEPENDENCIES=lowest composer test:packaging
```

The default `highest` mode runs `composer install`. The second command uses
`composer update --prefer-lowest --prefer-stable` in both disposable installations.
Both modes leave the checkout's lock file untouched. CI runs both on PHP 8.3
with `CHANGELOG_PACKAGING_DIRECT=1` to run the fixture commands without RTK.

The [packaging fixture](PackagingFixture.php) copies tracked and unignored files into a temporary
Git repository and creates an archive using [`.gitattributes`](../../.gitattributes).
Composer installs the extracted archive as a path repository with
`symlink: false` and a synthetic version of `0.6.0`. Each installation must
match the archive exactly. Development dependencies, plugins and scripts
are disabled.

Leave `CHANGELOG_PHAR_CANDIDATE` unset to test the committed `dist/changelog`.
To test another [compiled CLI](../../docs/phar.md), set the variable to a regular
file. An empty path, a missing file or a symbolic link fails the suite.
Only the temporary copy receives the selected bytes.

Each run provides its own process environment, HOME, Composer homes/cache, Git
identity and consumer repositories. It does not change the user's global
Composer installation or credentials. GitHub tokens are removed and the API
base points to a reserved `.invalid` domain. No GitHub operation is requested.
Synthetic Git tags and an applied version transaction exist only in the
temporary consumer repositories.

## What the tests verify

- Under `.github/` the archive contains exactly six public `action.yml` files.
  Each Action directory resolves `../../../dist/changelog` to the packaged PHAR.
  The fixture compares the Action metadata, PHAR, Composer manifest and lock,
  license and all resources byte for byte. The archive excludes `src/`, `bin/`,
  scripts, tests, docs and generated agent directories.
- The shipped PHP contribution example with success, missing input, collision
  and I/O failure, plus the skill's inline CLI commands and read-only preview.
- Composer installs only `fast-forward/changelog`. The PHAR embeds its libraries
  and keeps the PHP service classes private. The fixture checks that the CLI
  preserves its installed version and ignores a nested autoloader, the consumer's
  autoloader and an external service provider that would throw if executed.
- Both Composer proxies list the public commands and display help for the
  contributor, maintenance, `install` and `github` commands.
- Consumer working-directory behavior, fragment-only defaults, ignored implicit
  PHP configuration, collision rejection and opt-in scoped commits that preserve
  unrelated staged and unstaged work.
- Read-only status/version/backfill/format plans and drift checks against local
  tag history, contribution checks, one fixture-only consolidation, exact notes
  and explicit notes output.
- Plain history and release diffs without a tracked plan file or generated
  metadata comments, private-journal cleanup, and a non-Git consumer.
- Legacy pending descriptions promoted once into the concrete version, with no
  retained Unreleased heading or duplicate fix category.
- A real fixture consolidation commit using the CLI's exact commit message and
  read-only publication validation from committed Git blobs, without remote writes.

Set `CHANGELOG_PACKAGING_ROOT` to test a different package checkout.
To reuse a cache, set `CHANGELOG_PACKAGING_CACHE` to the `composer-cache`
directory of a previous packaging fixture under the system temporary directory.
The suite rejects the user's normal Composer cache.

These integration checks live outside the unit suite and its source coverage
gate. Unit tests continue to replace filesystem, process, network and environment
collaborators with doubles.

Archive checks do not exercise GitHub's remote Action downloader. A separate
Linux smoke test must reference the reviewed commit as
`php-fast-forward/changelog/.github/actions/check@<reviewed-sha>`, validate the
exact PR checkout and retain its run evidence. Local Action invocation after a
Git checkout exercises a different distribution path.
