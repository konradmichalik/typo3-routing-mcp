# AGENTS.md

Guidance for coding agents working in this repository.

## Project overview

TYPO3 extension `typo3_routing_mcp` (`konradmichalik/typo3-routing-mcp`), a satellite of [`konradmichalik/typo3-routing`](https://github.com/konradmichalik/typo3-routing). It exposes routes annotated with `#[McpTool]` as MCP tools over a Streamable HTTP endpoint (`/_mcp` by default, configurable via `endpointPath`), using `mcp/sdk` for protocol and transport. Pre-1.0.

- Extension key: `typo3_routing_mcp`
- Supported PHP and TYPO3 versions: `require` in `composer.json`
- Requires `konradmichalik/typo3-routing` `^1.6.1` (`RouteInvoker` and `JsonSchemaMapper` seam)

## Structure

- `Classes/Attribute/McpTool`: opt-in marker on a controller method that already carries `#[Route]`. No attribute, no tool
- `Classes/DependencyInjection/McpToolCompilerPass`: runs after the core `RouteCompilerPass`, collects `#[McpTool]` routes and applies the compile-time exclusions (session-scoped auth, request token)
- `Classes/Mcp/`: `ExposurePolicy` (request-time environment check), `ToolCatalog`, `ToolDefinition`, `InputSchemaFactory` (flat JSON Schema per tool), `OutputSchemaFactory` (tool `outputSchema` from the route's `#[Returns]`, only for DTOs whose property types map precisely), `RouteToolHandler` (binds a tool to its route and the current request for `Builder::add()`), `ToolInvoker` (maps the route response to an MCP `CallToolResult`, with `structuredContent` for a JSON object body, and one `info` log line per completed route call without arguments)
- `Classes/Http/`: `McpAuthGuard` (bearer-token gate) and `McpEndpointMiddleware` (PSR-15, registered in `Configuration/RequestMiddlewares.php`, builds a fresh `mcp/sdk` server per request)
- `Classes/Command/McpToolsCommand`: `routing:mcp:tools`, lists annotated routes and their exposure status, supports `--json`
- `Configuration/`: services, middleware, TYPO3 configuration
- `Tests/Unit/`, `Tests/Functional/`: PHPUnit tests
- `Tests/Acceptance/Fixtures/`: fixtures for the DDEV instances, including a sitepackage with a demo `#[McpTool]` route. Seeded by the DDEV add-on, then maintained here. `.editorconfig` exempts them from the EditorConfig lint
- `Tests/CGL/`: isolated Composer project with the code style and analysis tooling. Its `composer.lock` is committed and updated by Renovate, so tool releases only reach CI through a Renovate PR

Logging: `McpEndpointMiddleware` hands its logger to `mcp/sdk`. At `debug` level the SDK itself logs tool arguments and results, so keep the `typo3_routing_mcp` channels at `warning` or above where those may hold personal data.

## Development commands

Requires [DDEV](https://ddev.readthedocs.io/en/stable/). Quality tools live in the separate Composer project `Tests/CGL/`, invoked via `ddev cgl` or `composer cgl`.

```bash
ddev start
ddev composer install

ddev cgl lint                  # Composer, EditorConfig, language files, PHP CS Fixer
ddev cgl fix                   # auto-fix
ddev cgl sca                   # PHPStan
ddev cgl migration             # Rector
ddev cgl analyze               # missing and unused Composer dependencies

ddev install all               # real TYPO3 13 and 14 instances
ddev mcp-inspect [13|14]       # point the MCP Inspector at /_mcp
```

The EditorConfig step needs `.git` visible in the container. After `git init`, run `ddev restart`.

## Testing

```bash
ddev composer test             # unit and functional tests, no coverage
ddev composer test:coverage    # unit and functional tests with merged coverage (pcov, no Xdebug needed)
ddev composer test:functional  # functional tests only
```

`Tests/Functional/Http/McpEndpointTest` sends real requests to `/_mcp` through the frontend middleware stack with the sitepackage fixture, so SDK bumps that change protocol behaviour fail there. `phpunit.xml` bootstraps `Tests/Unit/UnitTestsBootstrap.php`, which initializes the TYPO3 `Environment` once per process, and registers `konradmichalik/ttt` as PHPUnit extension. `phpunit.functional.xml` does not register it. Functional tests use SQLite unless `typo3DatabaseDriver` is set in the environment. Both PHPUnit configs fail on warnings and risky tests.

CI runs the reusable `tests-typo3` workflow on the PHP and TYPO3 versions in `.github/workflows/tests.yml`, with highest and lowest dependencies. It also runs CGL, a security workflow and OpenSSF Scorecard. `docs-check.yml` runs the shared repo-docs check (check-docs and markdownlint) on pull requests and pushes to `main`.

Translation files and keys are checked by `ddev composer lint:translations` (`move-elevator/typo3-translation-validator`, validation errors, orphans and missing references fail the run). The validator is not in `composer.json`: `.github/workflows/translations.yml` calls the reusable translations workflow, which installs it in CI. Locally add it first with `ddev composer config allow-plugins.move-elevator/composer-translation-validator true` and `ddev composer require --dev move-elevator/typo3-translation-validator`, and restore `composer.json` and `composer.lock` afterwards.

## Code style and static analysis

- PHPStan level 8 with `phpstan-typo3-preset` (`Tests/CGL/phpstan.neon`). Exceptions go below the marked line with a comment, the baseline is a last resort
- Dead code detection (`shipmonk/dead-code-detector` with `konradmichalik/phpstan-typo3-dead-code`) runs inside `sca`. Usages in tests do not count. Public API that nothing in the repository calls needs `@api`
- The ttt rule `ttt.directGlobalState` flags direct changes of `$GLOBALS`, `putenv()` and singletons in tests. Use the ttt attribute instead
- Read the current time from the injected `Context`. `time()`, `date()` without a timestamp and `new DateTimeImmutable()` without an argument are disallowed in `Classes/`. Tests that reach such code need `#[FreezeTime]` from ttt
- Exception codes are checked by `konradmichalik/phpstan-exception-codes`: every `throw` needs a code between `1000000000` and `2147483647`, and a code is thrown in one place only
- PHP CS Fixer with `konradmichalik/php-cs-fixer-preset` (`Tests/CGL/.php-cs-fixer.php`). It generates the license header, run `ddev cgl fix:php`
- Rector for TYPO3 and PHP 8.2 modernization (`Tests/CGL/rector.php`)
- `declare(strict_types=1)` everywhere, `final readonly` where sensible
- Dependencies used directly must be declared in `composer.json`, the dependency analyser flags shadow dependencies

## Git workflow

- Branch from `main`, open a pull request
- Commit format: `<type>: <description>` with type one of feat, fix, refactor, docs, test, chore, perf, ci
- The type is mandatory on commits and on PR titles. `.github/workflows/pr-labels.yml` turns it into a label and `.github/release.yml` sorts the generated release notes by it: `feat` and `perf` are Improved, `fix` is Fixed, `docs` is Documentation, `chore(deps)` is Dependencies, `refactor`, `test`, `ci` and `chore` are Changed. Other types end up in Other changes. The scope `security` (`fix(security):`) marks a security fix, a `!` (`feat!:`) a breaking change
- No co-author trailers
