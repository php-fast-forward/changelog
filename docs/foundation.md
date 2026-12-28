# Contributor quality and reusable foundation

Use this guide when contributing code or reusing the package's development
setup. Start with `composer check`; the sections below explain its quality
requirements. Runtime users can follow [adoption](adoption.md) independently.

## Reusing the development setup

The files below can be adapted to another PHP library. They are a reference,
not a generator or synchronization service, and require no DevTools dependency.

| Reusable base | What to adapt |
| --- | --- |
| `composer.json` structure, PSR-4 autoload, dev tools and scripts | Name, description, runtime PHP constraint, source/test namespaces, paths and package dependencies |
| `phpunit.xml.dist` unit isolation and strict coverage metadata | Test namespace, suite paths, bootstrap and exclusions that keep functional tests out of the unit suite |
| `rector.php`, `ecs.php` and `scripts/` | Minimum PHP target, package-owned paths, style decisions and coverage checks |
| `.github/workflows/repository-ci.yml` | PHP versions, supported operating systems, pinned Actions and branch triggers |
| `CONTRIBUTING.md` and scoped `AGENTS.md` | Actual development workflow, responsibilities and instruction hierarchy |
| `README.md`, `docs/`, PR template and badges | Real installation, public API, commands, URLs, default branch and workflow names |
| License, authors, copyright, support and funding metadata | Preserve real provenance; set actual maintainers and license instead of inventing identities |

The base dev tools are PHPUnit, its coverage component, Prophecy and its PHPUnit
integration when mocks need it, Rector, ECS and PHP Parser for the PHPDoc gate.
They stay under `require-dev`; executing the consumer CLI loads none of them.
For an ordinary library, remove `bin`, CLI smoke tests and CLI-specific runtime
dependencies. Do not invent empty classes or artificial tests for coverage.

The runtime choices belong to this package; see [requirements and compatibility](dependencies.md)
for the actual ranges. A different library chooses its own Console, filesystem,
process, container and clock boundaries rather than copying these dependencies.

## Formatting and PHP target

PHP is `^8.3`, with Composer's development platform fixed at `8.3.0`. Rector
uses `withPhpVersion(PHP_83)` and `withPhpSets(php83: true)` so an upgrade
cannot silently opt into syntax requiring PHP newer than 8.3.
The initial quality, dead code and type declaration levels are deliberately
incremental. Raise a level in a reviewed change and retest public API, doubles
and coverage. ECS uses the existing PER prepared set, alphabetic imports and
PHPDoc alignment/indentation/trim without deleting semantic descriptions.

Readability rules add a blank line before `return`, `throw`, `continue` and
`break` when another statement precedes them. Constructor parameters use separate
lines; long argument lists wrap around 120 columns while intentional multiline
layouts stay multiline. Keep a blank line before each new attributed command
parameter or input property, with its attribute directly attached to that
parameter/property. Multiline argument spacing preserves these groups.
Runtime preparation and installation flags use separate logical blocks.
Workflow shell guards and long commands use continuation lines without
changing their arguments or expressions. Opaque strings, class names and pinned
references may exceed the wrapping target when splitting would harm clarity.
Git attributes keep PHP and the CLI executable in LF on every checkout, including
Windows. ECS also selects LF explicitly, matching `.editorconfig` and preventing
the native Windows line ending from changing formatter results.

## Validation and coverage

PHPUnit 12 discovers six suites in `phpunit.xml.dist`. Run `vendor/bin/phpunit`
for all six or select one with `vendor/bin/phpunit --testsuite workflow`, for
example. A full run needs the tools for every suite, including Bash and Node.js
for workflow tests and Composer, Git, tar and RTK for local packaging tests.

| Suite | Command | What it checks |
| --- | --- | --- |
| `unit` | `composer test` or `composer test:unit` | Source behavior with injected doubles. |
| `integration` | `composer test:integration` | Real Git operations with disposable repositories and synthetic HTTP. |
| `workflow` | `composer test:workflows` | Workflow contracts and isolated event fixtures. |
| `packaging` | `composer test:packaging` | Archive contents, local and global Composer installations and the packaged skill. |
| `phar` | `composer test:phar` | The [compiled CLI](phar.md) in disposable projects. |
| `quality` | `composer quality:verify` | Passing and failing examples for the development checks. |

`composer check` runs manifest and platform checks, code quality checks, the
`quality` suite and unit coverage. Run other functional suites separately.
Install dependencies for these checks with `--no-plugins --no-scripts`.
The [documentation build](documentation.md) permits only the development
phpDocumentor shim plugin. After preparing it, run `composer --no-plugins docs:build`.

Production coverage includes
all `src/`; PHPUnit generates native Cobertura, Clover, HTML and per-class text
reports. `scripts/verify-coverage.php` enforces 100% native line totals and every executable
class, without rounding uncovered lines into success. `composer coverage:check`
regenerates the unit report through `test:coverage`, so the public gate cannot
reuse a stale report. `composer check` runs that suite once. The verifier rejects
malformed Cobertura and invalid counts, including a zero denominator.

This CLI package intentionally omits a version field and tracks `composer.lock`
for development and reproducible PHAR builds. Composer consumers receive the
ready executable with its libraries embedded. A library template may retain a
public PHP dependency graph and choose its own lockfile policy. Consumer releases
obtain identity from VCS tags.

Before extracting the reference, replace repository links, docs URLs, badges,
sponsor links and author/license data with verified values. Never copy
credentials, absolute host paths, installed tool state or the DevTools bootstrap.
Keep installation/global use and Changelog release automation in the product
contracts, not in a universal library baseline.

---

[Documentation index](index.md)
