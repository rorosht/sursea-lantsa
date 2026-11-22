# Discovered Tools

## Status
COMPLETE (discovered 2026-11-22)

## MCP Servers
- **None configured** — `C:\Users\User\.gemini\config\mcp_config.json` is empty (`0` bytes). Figma plugin skills are installed under `C:\Users\User\.gemini\config\plugins\figma\skills\`, not relevant to this backend/frontend refactor goal.

## Skills and Plugins
- **loop-engineer** (`C:\Users\User\.gemini\config\skills\loop-engineer\SKILL.md`) — Autonomous parallel agent loop orchestrator (`/loop-engineer`).
- **run-workflow** (`C:\Users\User\.gemini\antigravity\builtin\skills\run-workflow\SKILL.md`) — Python workflow orchestration script runner (`run_workflow` tool).
- **generative_ui** (`C:\Users\User\.gemini\antigravity\builtin\skills\generative_ui\SKILL.md`) — Interactive HTML widget rendering skill (not needed for this goal).

## Local System Tools and Runtimes
- **PHP 8.5.12 (CLI, ZTS Visual C++ 2022 x64)** — Primary runtime for Laravel 13, Artisan commands, and PHPUnit tests.
  - Binary path: `C:\wamp64\bin\php\php8.5.12\php.exe` (in `PATH` as `php`)
  - Exact invocation:
    - Version check: `php -v`
    - Syntax check a file: `php -l app/Http/Controllers/SomeController.php`
    - Artisan CLI: `php artisan <command>` (e.g. `php artisan route:list`, `php artisan config:clear`, `php artisan view:clear`)
- **Composer 2.10.3** — PHP dependency and autoloader manager.
  - Exact invocation:
    - Regenerate autoload maps (runs in sandbox): `composer dump-autoload`
    - Offline path repository install or autoload update: `composer update laravel/sanctum --no-interaction` (or copy/link from local vendor and register in `composer.json` + `composer dump-autoload`)
- **Local `laravel/sanctum` Package (Pre-downloaded on disk)** — Complete Laravel Sanctum source package compatible with Laravel 13 (`"illuminate/*": "^11.0|^12.0|^13.0"`), available locally so no internet access is required inside the sandbox.
  - Package directory: `C:\wamp64\www\it315\vendor\laravel\sanctum`
  - Contains: `src/`, `config/sanctum.php`, `database/migrations/2019_12_14_000001_create_personal_access_tokens_table.php`, `composer.json` (`Laravel\Sanctum\SanctumServiceProvider`)
  - Exact usage options (sandbox-compatible, zero network required):
    1. Copy `C:\wamp64\www\it315\vendor\laravel\sanctum` to `c:\wamp64\www\sursea\vendor\laravel\sanctum` (or configure a Composer `"path"` repository pointing to `C:/wamp64/www/it315/vendor/laravel/sanctum`), add `"Laravel\\Sanctum\\": "vendor/laravel/sanctum/src/"` to `composer.json` autoload (or update `vendor/composer/autoload_psr4.php` / `installed.json` and run `composer dump-autoload`), publish `config/sanctum.php` and the `personal_access_tokens` migration.
- **MySQL 8.4.7 (`sursea` database via WAMP)** — Local relational database configured in `.env` (`DB_CONNECTION=mysql`, `DB_HOST=127.0.0.1`, `DB_PORT=3306`, `DB_DATABASE=sursea`, `DB_USERNAME=root`, `DB_PASSWORD=""`).
  - Binary path: `C:\wamp64\bin\mysql\mysql8.4.7\bin\mysql.exe`
  - **Note on Sandbox**: Standard sandbox blocks TCP sockets (`127.0.0.1:3306`) with `SQLSTATE[HY000] [2002]`. Any command connecting to MySQL (such as `php artisan migrate` against the live MySQL `sursea` database) requires `BypassSandbox: true`, whereas PHPUnit tests use SQLite `:memory:` (`phpunit.xml`) and run inside the standard sandbox (`BypassSandbox: false`).
  - Exact invocation:
    - Run migrations against MySQL (requires `BypassSandbox: true`): `php artisan migrate --force`
    - Query MySQL via CLI (requires `BypassSandbox: true`): `C:\wamp64\bin\mysql\mysql8.4.7\bin\mysql.exe -u root sursea -e "SHOW TABLES;"`
- **Git 2.55.0.windows.5** — Version control system for checkpoints, status checks, and atomic commits.
  - Exact invocation:
    - Check status: `git status --short`
    - Check diff: `git diff`
    - Stage and commit: `git add -A && git commit -m "message"`
- **Node.js v26.8.1 & npm 12.0.2** — Frontend asset runtime (Vite 8 / Tailwind CSS 4 installed in `package.json`, though `sursea` primarily serves direct CSS/JS assets from `public/css/` and `public/js/`).
  - Exact invocation:
    - Check JS syntax with Node: `node --check public/js/shared.js`

## Project-Specific Tooling
- **Sandbox PHPUnit Test Runner (`run_tests.php`)** — Runs the full PHPUnit 12.5.12 test suite using SQLite `:memory:` (`phpunit.xml`). Note: in the Windows sandbox, PHPUnit's `bootstrap="vendor/autoload.php"` attribute fails `is_file()` checks unless `vendor/autoload.php` is required upfront and `bootstrap` is stripped from `phpunit.xml`.
  - Parent conversation scratch path (accessible from parent conversation): `php C:\Users\User\.gemini\antigravity\brain\9b02b959-69d3-4cd9-966c-1b237dd54f1a\scratch\run_tests.php`
  - Subagent-safe sandbox command (works inside ANY subagent sandbox without cross-brain permission issues):
    - Run all tests: `php -r "require 'vendor/autoload.php'; $x = str_replace('bootstrap=\"vendor/autoload.php\"', '', file_get_contents('phpunit.xml')); $f = sys_get_temp_dir().'/phpunit-sandbox.xml'; file_put_contents($f, $x); exit((new PHPUnit\TextUI\Application)->run(['phpunit', '--configuration', $f, '--colors=never']));"`
    - Run a single test file: `php -r "require 'vendor/autoload.php'; $x = str_replace('bootstrap=\"vendor/autoload.php\"', '', file_get_contents('phpunit.xml')); $f = sys_get_temp_dir().'/phpunit-sandbox.xml'; file_put_contents($f, $x); exit((new PHPUnit\TextUI\Application)->run(['phpunit', '--configuration', $f, '--colors=never', 'tests/Feature/SurigaoPortsTest.php']));"`
- **Laravel Pint (`vendor/bin/pint`)** — PHP code style fixer included in `require-dev`.
  - Exact invocation: `php vendor/laravel/pint/builds/pint --test`
- **Laravel Artisan (`artisan`)** — Application CLI for route inspection, cache clearing, and migrations.
  - Exact invocation:
    - List routes: `php artisan route:list`
    - Clear compiled views/config: `php artisan optimize:clear`

## API Credentials Configured in Environment (Names Only)
From `.env` (no external third-party secret keys configured; local configuration only):
- `APP_KEY`
- `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`
- `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION`, `AWS_BUCKET` (empty placeholders)

## Not Relevant to This Goal
- Figma skills (`figma-use`, `figma-design-to-code`, `figma-generate-library`, etc.) — project UI already exists in `resources/views/welcome.blade.php`, `public/css/sursea.css`, and `public/js/sursea.js` and must keep its exact design.
- `generative_ui`, `mcp-app-development`, `migrate-agent-settings`, `migrate-workflows` skills.

## Newly Discovered Resources (Online — Unconfirmed Local)

## Resource Usage Guide
- `php-syntax-check` → `php -l <path/to/file.php>`
- `js-syntax-check` → `node --check <path/to/file.js>`
- `phpunit-all` → `php vendor/phpunit/phpunit/phpunit --colors=never`
- `phpunit-file` → `php vendor/phpunit/phpunit/phpunit <tests/Feature/FileTest.php> --colors=never`
- `phpunit-parent-runner` → `php C:\Users\User\.gemini\antigravity\brain\9b02b959-69d3-4cd9-966c-1b237dd54f1a\scratch\run_tests.php`
- `artisan-routes` → `php artisan route:list`
- `artisan-migrate-mysql` → `php artisan migrate --force` (with `BypassSandbox: true` for live MySQL `sursea` DB)
- `composer-autoload` → `composer dump-autoload`
- `local-sanctum-source` → `C:\wamp64\www\it315\vendor\laravel\sanctum`
- `mysql-cli` → `C:\wamp64\bin\mysql\mysql8.4.7\bin\mysql.exe -u root sursea -e "<SQL>"` (with `BypassSandbox: true`)
- `git-status` → `git status --short`
- `git-commit` → `git add -A && git commit -m "<message>"`
