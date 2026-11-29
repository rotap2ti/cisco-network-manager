# Repository Guidelines

## Ambiente e limites do projeto

O Cisco Network Manager está instalado em um WordPress de laboratório executado em Ubuntu. O servidor WordPress compartilha a rede local dos equipamentos Cisco gerenciados. Os dispositivos são exclusivamente de laboratório e podem ser usados em testes reais.

O trabalho autorizado pode incluir desenvolvimento, correções, refatorações, ampliação do código, criação/edição/remoção de arquivos do projeto, testes de conectividade SSH e testes funcionais com os equipamentos de laboratório. Também são permitidos comandos de diagnóstico Cisco IOS, IOS XE e Catalyst. Alterações de configuração nos equipamentos podem ser propostas e realizadas dentro dos limites abaixo. Alterações no banco de dados exclusivo do plugin são permitidas quando necessárias, com proteção contra perda de dados.

Limites obrigatórios:

- Modifique arquivos somente dentro de `/var/www/html/wordpress/wp-content/plugins/cisco-network-manager/`.
- Não altere outros plugins, o WordPress Core, configurações do Ubuntu/Apache/PHP ou serviços do sistema, arquivos pessoais ou projetos de terceiros.
- Não execute comandos destrutivos em equipamentos sem apresentar previamente a operação e solicitar autorização explícita.
- Não apague configurações existentes nos equipamentos nem remova dados existentes sem autorização explícita.
- Preserve credenciais, chaves SSH e demais informações confidenciais; nunca as inclua em código, logs, commits ou relatórios.
- Não presuma compatibilidade de comandos Cisco entre modelos ou versões de IOS.
- A autorização para testar não autoriza operações destrutivas nem remoção de dados: nesses casos, solicite aprovação para a operação específica.

## Project Structure & Module Organization

This is a WordPress plugin. The entry point is `cisco-network-manager.php`; PHP implementation lives in `includes/`, organized by responsibility (`Admin`, `Rest`, `Services`, `Database`, `Ssh`, and `Session`). Screens are rendered from `templates/`, with shared fragments in `templates/partials/`. Browser code and styles are in `assets/js/` and `assets/css/`; third-party libraries are under `assets/vendor/`. `bin/session-worker.php` runs the persistent PHP CLI process for terminal sessions. There is no dedicated test directory.

## Build, Test, and Development Commands

No build system, dependency manifest, or automated test command is configured. The plugin runs in the laboratory WordPress installation; terminal features require PHP `ssh2` in web PHP and CLI. Check PHP syntax with:

```sh
find . -name '*.php' -not -path './assets/vendor/*' -print0 | xargs -0 -n1 php -l
```

Use **Cisco NM → Configurações → Requisitos** to check runtime prerequisites. Exercise affected REST endpoints and admin screens in the laboratory WordPress site. Real SSH and functional tests against laboratory devices are authorized, subject to the device-safety limits in this file.

## Coding Style & Naming Conventions

Follow the PHP style: four-space indentation, `ClassName` classes, `camelCase` methods, and `snake_case` hooks, options, and database fields. Keep classes in their existing directories and follow autoloader conventions. Escape template output and use WordPress APIs for authorization, nonces, and database access. Preserve command-policy and secret-redaction safeguards. JavaScript uses descriptive lower-case names such as `terminal.js`; match surrounding formatting and avoid unsafe HTML insertion.

## Testing Guidelines

There is no configured PHPUnit, JavaScript test runner, or coverage requirement. Run the PHP syntax check above for PHP changes. Prefer real tests on laboratory devices when practical. Before device-specific commands, identify the device model, operating system and version; prefer diagnostic commands before configuration commands. Verify affected screens, REST flows, SSH behavior and supported device/version combinations. Record results and incompatibilities without exposing credentials or sensitive network details. Test changes incrementally and preserve existing functionality. Avoid generated dependencies and vendor changes unless required.

## Commit & Pull Request Guidelines

Use an imperative subject naming the area changed (for example, `Fix session timeout handling`). After review and approval of the changes, create Git commits as requested by the project workflow. Pull requests should describe the user-visible change, note configuration or security effects, link related issues, include screenshots for admin UI changes, and list checks performed. Never include credentials, keys, confidential device information, or session logs in commits.

## Security & Configuration

Keep secrets in the documented WordPress configuration mechanisms. Changes to SSH, REST authorization, command policy, encryption, or audit logging should be reviewed with their security boundaries in mind. Treat every Cisco command as model- and version-specific until verified. Do not perform destructive device operations or remove existing plugin/device data without the explicit authorization required above.
