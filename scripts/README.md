# Development scripts

Consumer archives exclude these development scripts. Contributors use
`php bin/changelog` after installing development dependencies. Consumers
and composite Actions run the compiled CLI.

| File | Actual callers | Responsibility |
| --- | --- | --- |
| `lint.php` | `composer lint` → `quality` → `check` | Validate syntax of package-owned PHP files. |
| `php-files.php` | Syntax checker and quality fixtures | Share the bounded owned-file inventory, excluding vendor and unrelated paths. |
| `phpdoc.php` | `composer phpdoc` → `quality` → `check` | Use the PHP AST to require method summaries, exactly one described tag per declared parameter, and described returns for non-constructor methods; constructors cannot declare a return tag. Semantic accuracy remains a review responsibility. |
| `verify-coverage.php` | `composer test:coverage` → `check` | Validate the unit suite's Cobertura report and enforce 100% executable source-line coverage. |

There are no Node scripts, npm dependencies or skill-alias generation steps in
this directory. The former `skills-sync` helper and its tests existed only to
maintain the retired host links; they have no role after the published skill
moves to `resources/skills/fast-forward-changelog`.

Run `composer check` for these gates, style and unit coverage. It includes
`composer quality:verify`, which runs the [quality suite](../tests/Quality/)
against temporary passing and failing examples. The separate
[packaging suite](../tests/Packaging/) checks installed consumers and the
distributed skill with `composer test:packaging`.

## PHAR staging

`phar/prepare.php NEW_RUNTIME_DIRECTORY` is the CI build preparation, following
`extra.phar.runtime-packages`. It copies runtime source/resources, restores the
private Composer manifest/autoloader and resolves exact locked package records
with Packagist, plugins and scripts disabled. Box remains the isolated compiler.
This helper is not exported to or executed by consumers. See [PHAR distribution](../docs/phar.md).
