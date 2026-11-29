# Repository Guidelines

## Project Structure & Module Organization

This is a WordPress plugin. The entry point is `cisco-network-manager.php`; PHP implementation lives in `includes/`, organized by responsibility (`Admin`, `Rest`, `Services`, `Database`, `Ssh`, and `Session`). Screens are rendered from `templates/`, with shared fragments in `templates/partials/`. Browser code and styles are in `assets/js/` and `assets/css/`; third-party libraries are under `assets/vendor/`. `bin/session-worker.php` runs the persistent PHP CLI process for terminal sessions. There is no dedicated test directory.

## Build, Test, and Development Commands

No build system, dependency manifest, or automated test command is configured. Install and activate the plugin in WordPress for local development; terminal features require PHP `ssh2` in web PHP and CLI. Check PHP syntax with:

```sh
find . -name '*.php' -not -path './assets/vendor/*' -print0 | xargs -0 -n1 php -l
```

Use **Cisco NM → Configurações → Requisitos** to check runtime prerequisites. Exercise affected REST endpoints and admin screens in a local WordPress site.

## Coding Style & Naming Conventions

Follow the PHP style: four-space indentation, `ClassName` classes, `camelCase` methods, and `snake_case` hooks, options, and database fields. Keep classes in their existing directories and follow autoloader conventions. Escape template output and use WordPress APIs for authorization, nonces, and database access. Preserve command-policy and secret-redaction safeguards. JavaScript uses descriptive lower-case names such as `terminal.js`; match surrounding formatting and avoid unsafe HTML insertion.

## Testing Guidelines

There is no configured PHPUnit, JavaScript test runner, or coverage requirement. Run the PHP syntax check above for PHP changes. Manually verify affected screens or REST flows locally; SSH-dependent changes need a suitable test device or SSH environment. Avoid generated dependencies and vendor changes unless required.

## Commit & Pull Request Guidelines

Git history is unavailable, so no repository-specific commit convention can be confirmed. Use an imperative subject naming the area changed (for example, `Fix session timeout handling`). Pull requests should describe the user-visible change, note configuration or security effects, link related issues, include screenshots for admin UI changes, and list checks performed.

## Security & Configuration

Never commit device credentials, encryption keys, real IP inventories, or session logs. Keep secrets in the documented WordPress configuration mechanisms. Changes to SSH, REST authorization, command policy, encryption, or audit logging should be reviewed with their security boundaries in mind.
