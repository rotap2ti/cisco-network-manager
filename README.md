# Cisco Network Manager (plugin WordPress)

Gerencia roteadores e switches Cisco (IOS, IOS-XE, CME, Catalyst) por **SSH direto, usando somente a extensão PHP `ssh2`**.
Não há servidor Linux intermediário, FastAPI, Python, Netmiko, Paramiko nem gateway SSH externo: o PHP do próprio servidor do WordPress abre as conexões.

Versão 1.0.0 · PHP ≥ 7.4 · WordPress ≥ 5.8 · Licença GPL-2.0-or-later

---

## 1. O que o plugin faz

| Área | Recursos |
|---|---|
| **Terminal web** | Terminal interativo (xterm.js só *exibe*; visual de console/PuTTY), sessão **persistente entre requisições HTTP**, contexto real da CLI (`Router>` → `Router#` → `Router(config)#`), `?` e Tab consultam o equipamento, paginação `--More--`, perguntas `[confirm]`, senhas sem eco, Ctrl+C, histórico (↑/↓), limpar tela, desconectar e reconectar, retomada ao recarregar a página. |
| **Equipamentos** | Cadastro/edição/exclusão, credenciais cifradas, teste de conexão, fixação (pinning) da chave de host, perfil de compatibilidade `legacy` para IOS antigo, ativar/desativar, monitoramento por equipamento. |
| **Consultas** | Informações (`show version`/`inventory`), interfaces, rotas, CPU/memória, vizinhos CDP/LLDP, VLANs, configuração atual e de inicialização — sempre a saída **real** do equipamento + uma versão interpretada em tabela. |
| **Monitoramento** | WP-Cron coleta CPU, memória, uptime e estado das interfaces; gráficos e histórico (Chart.js). |
| **Sessões** | Lista, encerra (própria ou, com permissão administrativa, de outros), expira por inatividade/tempo máximo/abandono, limites por usuário/equipamento/global. |
| **Painel** | Totais, online/offline, alertas, últimas conexões/operações/falhas de autenticação, gráficos. |
| **Favoritos** | Comandos frequentes (por usuário ou compartilhados), executados como linha comum (passam pela mesma política). |
| **Auditoria** | Quem, quando, equipamento, comando (com segredos mascarados), resultado, tempo, IP de origem. **Nunca** grava senhas. |

Nenhuma resposta do equipamento é simulada: o que aparece no terminal e nas consultas é exatamente o que o equipamento devolveu pelo SSH.

---

## 2. Requisitos

* PHP 7.4 ou superior (testado em 8.3), Linux/Unix (usa `/bin/sh`, sockets Unix e `proc_open`).
* **Extensão `ssh2` no PHP do servidor web (FPM/Apache) _e_ no PHP CLI** (o worker de sessão roda no CLI).
* Extensões: `sodium` (criptografia das credenciais), `openssl` e `mbstring` (recomendadas).
* Função `proc_open` habilitada (fora de `disable_functions`) e um PHP CLI executável pelo usuário do servidor web.
* HTTPS no site (os comandos trafegam entre navegador e WordPress).
* WP-Cron funcionando (ou um cron do sistema chamando `wp cron event run --due-now`).

A tela **Cisco NM → Configurações → Requisitos** verifica tudo isso e mostra como corrigir. Se a extensão `ssh2` estiver ausente, um aviso no painel do WordPress explica como habilitá-la.

### Instalando a extensão `ssh2`

```bash
# Debian / Ubuntu
sudo apt install php-ssh2            # ou php8.3-ssh2
sudo systemctl restart php8.3-fpm apache2     # ajuste ao seu serviço

# RHEL / AlmaLinux / Rocky (Remi/EPEL)
sudo dnf install php-pecl-ssh2
sudo systemctl restart php-fpm httpd

# Qualquer Linux, via PECL
sudo apt install libssh2-1-dev php-dev        # ou: dnf install libssh2-devel php-devel
sudo pecl install ssh2-1.3.1
echo "extension=ssh2.so" | sudo tee /etc/php/8.3/mods-available/ssh2.ini
sudo phpenmod ssh2

# Docker (imagem php:fpm)
apt-get update && apt-get install -y libssh2-1-dev
pecl install ssh2-1.3.1 && docker-php-ext-enable ssh2

# cPanel / CloudLinux: Select PHP Version → Extensions → marque "ssh2"
```

Confirme nos **dois** PHPs:

```bash
php -m | grep ssh2                                   # CLI
php -r 'var_dump(extension_loaded("ssh2"));'
# e, para o PHP-FPM/Apache: Cisco NM → Configurações → Requisitos
```

---

## 3. Instalação e primeiros passos

1. Envie a pasta `cisco-network-manager/` para `wp-content/plugins/` (ou instale o ZIP em *Plugins → Adicionar novo → Enviar plugin*) e ative.
2. Na ativação o plugin cria as tabelas, concede as capabilities ao papel *Administrador*, gera a chave de criptografia (veja §6.2) e agenda o WP-Cron.
3. **Recomendado:** defina a chave no `wp-config.php` (fora do diretório web) antes de cadastrar equipamentos:
   ```php
   // gere com:  php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'
   define('CNM_ENCRYPTION_KEY', 'COLE-AQUI-O-BASE64-DE-32-BYTES');
   ```
4. **Cisco NM → Equipamentos → Adicionar**: nome, **endereço IP** (somente IP literal), porta, usuário, senha *ou* chave privada, senha de enable (opcional), perfil de compatibilidade.
5. Clique em **Testar conexão**. Na primeira vez o plugin mostra o *fingerprint* apresentado pelo equipamento **sem enviar nenhuma credencial**. Compare com o do equipamento por um canal seguro (`show ip ssh` / `crypto key` no console) e clique em **Confiar nesta chave**. Só então a autenticação é feita.
6. **Cisco NM → Terminal**: escolha o equipamento e conecte.

### No equipamento (boas práticas)

```
ip domain-name exemplo.local
crypto key generate rsa modulus 2048
ip ssh version 2
username cnm privilege 15 secret ********     ! ou o nível mínimo necessário
line vty 0 4
 login local
 transport input ssh
```

Prefira um usuário dedicado, com o **menor privilégio** necessário, e AAA/TACACS+ com autorização por comando: a autorização definitiva deve estar no equipamento (veja §6.3).

---

## 4. Arquitetura

### 4.1 Por que existe um *worker*

Requisições HTTP do PHP são independentes e curtas: ao fim de cada uma, os recursos (inclusive `ssh2_connect`/`ssh2_shell`) são destruídos. Um terminal interativo precisa de **uma conexão SSH viva entre uma tecla e outra**. Guardar o recurso SSH em *transient*, *option* ou tabela é impossível (um recurso não é serializável) e o plugin **não faz isso**.

Solução, 100 % PHP: cada sessão de terminal é um **processo PHP CLI** (`bin/session-worker.php`) que mantém `ssh2_connect` + `ssh2_shell` e escuta num **socket Unix local**. As requisições REST do WordPress, independentes entre si, falam com o worker por esse socket.

```
 Navegador                    Servidor web (PHP-FPM/Apache)                 Worker (PHP CLI)                Equipamento
 ─────────                    ─────────────────────────────                 ────────────────                ───────────
 xterm.js (só exibe)  ──HTTPS──▶  REST cisco-nm/v1  (cookie + nonce,
 terminal.js                      capability, IP, dono da sessão)
   • edita a linha                    │
   • long-poll da saída               ▼  IPC JSON (1 linha por mensagem)
                                  SessionManager ───────────────────────▶  socket Unix 0600  ──ssh2──▶  Cisco IOS
                                  (token → sessão → dono)                  (dir. 0700, HMAC)             (shell real)
                                                                           • anel de saída (offsets absolutos)
                                                                           • CommandPolicy por linha
                                                                           • auditoria em JSONL
```

* O **navegador** só conhece um *token de sessão* (256 bits). O banco guarda apenas o **hash** do token.
* O **worker** nasce com a configuração (incluindo credenciais já descriptografadas, em memória) por um **pipe** (stdin) — nunca por argv, variáveis de ambiente ou disco. O socket fica num diretório `0700`, com permissão `0600`, e cada mensagem IPC exige um segredo derivado por HMAC da chave mestra (não armazenado).
* O socket Unix **não é um endpoint de rede**: nada é exposto à internet.

### 4.2 Ciclo de uma sessão

1. `POST /sessions {router_id}` — o WordPress valida login, capability, IP do cliente, lockout por falhas de autenticação, limites de sessões, requisitos; lê o equipamento **do cadastro** e inicia o worker.
2. O worker conecta, **confere a chave de host antes de enviar qualquer credencial**, autentica, abre o shell, entra em *enable* (se houver senha de enable cadastrada) e publica o estado `ready`.
3. `GET /sessions/{token}/output?from=N&wait=8` — *long-poll*: o worker responde assim que houver bytes novos (ou estado novo). A saída é aplicada ao xterm exatamente como veio.
4. `POST /sessions/{token}/input` — o navegador envia a linha no **Enter**; o servidor a valida no momento do envio e só então o worker a escreve no shell do equipamento.
5. `DELETE /sessions/{token}`, expiração (inatividade, tempo máximo, abandono) ou queda do equipamento encerram o worker; a auditoria pendente é importada para `cisco_logs`.

### 4.3 O terminal e o contexto da CLI

O prompt, o modo (`>`, `#`, `(config)#`, `(config-if)#`…) e a paginação **vêm do equipamento**; o plugin apenas os detecta (`PromptDetector`) para saber se pode aceitar uma linha (`prompt`), uma tecla do paginador (`more`), uma resposta (`dialog`/`secret`) ou se há comando em execução (`busy`).

* **Edição local, validação no servidor:** a linha é editada no navegador (setas, Home/End, Ctrl+A/E/U/K/W, Ctrl+L para limpar, histórico ↑/↓) e enviada inteira no Enter. O servidor valida exatamente os bytes que serão enviados.
* **`?` e Tab são perguntas reais ao equipamento:** `?` envia `<linha>?` e mostra a ajuda devolvida, depois limpa o buffer do equipamento e redesenha a linha local; Tab envia `<linha><TAB>` e aplica o completamento devolvido. Abreviações (`conf t`, `sh ip int br`) funcionam porque quem as interpreta é o IOS.
* **Senhas (`Password:`)** entram em modo secreto: sem eco, fora do histórico, fora de logs e da auditoria (registra-se só o tamanho).
* **Ctrl+C** descarta a linha no prompt ou interrompe o comando em execução (`ping`/`traceroute` usam Ctrl+Shift+6). Com texto selecionado, Ctrl+C **copia** em vez de interromper.
* Saídas assíncronas (syslog, `%LINK-3-UPDOWN`) aparecem sem destruir a linha que o usuário está digitando.

---

## 5. Permissões (capabilities)

O papel **Administrador** recebe todas na ativação. Para os demais papéis use **Configurações → Permissões** (matriz papel × capability).

| Capability | Permite |
|---|---|
| `cnm_view` | Ver painel, equipamentos, consultas e monitoramento |
| `cnm_terminal` | Abrir terminal, sessões e favoritos — **somente leitura** (`show`, `ping`, `traceroute`, navegação) |
| `cnm_terminal_config` | Terminal: comandos de configuração |
| `cnm_terminal_admin` | Terminal: comandos administrativos/destrutivos (`reload`, `copy`, `delete`, …) |
| `cnm_view_config` | Ver `running-config`/`startup-config` e `show` que expõem segredos |
| `cnm_manage_devices` | Cadastrar/editar/excluir equipamentos e credenciais; testar; confiar em chaves de host |
| `cnm_manage_sessions` | Ver e encerrar sessões **de outros usuários** |
| `cnm_view_logs` | Ver a auditoria |
| `cnm_manage_settings` | Alterar configurações (inclui binário do PHP CLI e diretório de execução: **conceda só a administradores**) |

As permissões do terminal são **reavaliadas a cada linha enviada**: revogar um perfil vale imediatamente, sem esperar o fim da sessão.

---

## 6. Segurança

### 6.1 Resumo das defesas

| Tema | Como é tratado |
|---|---|
| **Credenciais** | Cifradas em repouso (libsodium `secretbox`, nonce aleatório por valor). Descriptografadas só em memória, no instante da conexão. **Nunca** vão para JavaScript, HTML, respostas da API, argv/ambiente de processos, logs ou auditoria. Formulários de edição não pré-preenchem segredos (mostram só "definida"/"não definida"); campos vazios mantêm o valor atual. |
| **Chave de criptografia** | Fora do banco: `CNM_ENCRYPTION_KEY` (wp-config.php), `CNM_KEY_FILE` ou arquivo gerado em `wp-content/cnm-secrets/` (0600, com `.htaccess` e `index.php`). Quem lê só o banco não consegue ler credenciais, nem derivar o segredo do IPC. |
| **Chave de host SSH** | Fingerprint SHA-1 fixado por equipamento. Primeiro contato (*TOFU*) **somente por confirmação explícita** do administrador (o fingerprint é relido ao vivo e só é gravado se idêntico ao confirmado). Chave diferente da fixada ⇒ **conexão recusada antes de enviar credenciais**; reconfiar exige nova confirmação explícita, registrada com o fingerprint anterior. Nada é aceito silenciosamente. |
| **IP do equipamento** | O navegador só referencia equipamentos **por id do cadastro**; nenhum endereço vindo do navegador é usado para conectar. O cadastro aceita apenas IP literal (sem DNS, sem *rebinding*) e, se configurada, a lista de **destinos autorizados** (CIDR) é revalidada a **cada conexão** (sessões, consultas, testes, monitoramento). |
| **Isolamento de sessões** | Token de 256 bits; o banco guarda `sha256(token)`. Toda rota com token confere o dono. Encerrar/ver sessão de outro usuário exige `cnm_manage_sessions`; tentativas negadas são auditadas. |
| **CSRF** | REST: cookie + `X-WP-Nonce`. Telas de administração: `admin-post.php` só por POST com `check_admin_referer` e nonce por ação/registro. |
| **XSS** | Templates escapam toda saída (`esc_html`/`esc_attr`/`esc_url`). O JavaScript monta o DOM só com `textContent`/atributos (nada de `innerHTML`); a saída do equipamento vai ao xterm como dados. |
| **SQL** | Somente `$wpdb->prepare` (e `esc_like`); tabelas `{prefix}cisco_*` via `dbDelta`. |
| **Força bruta** | Contador de falhas de autenticação por equipamento (janela e bloqueio configuráveis) e limite de aberturas de sessão por usuário/minuto. |
| **Limites** | Sessões simultâneas por usuário, por equipamento e globais; timeout de inatividade; tempo máximo; encerramento de sessões abandonadas. |
| **Restrição por IP** | Lista opcional de IPs/CIDRs autorizados a usar o plugin (e de *proxies* confiáveis para ler `X-Forwarded-For`; sem proxy confiável o cabeçalho é ignorado). A tela recusa salvar uma lista que bloquearia o próprio administrador. Listas inválidas são recusadas (falhar fechado). |
| **Auditoria** | `cisco_logs`: usuário, equipamento, sessão, operação, comando **mascarado** (`Redactor`: `enable secret`, `username … password`, `snmp-server community`, chaves…), status, tempo, IP. Retenção configurável. |
| **Worker/IPC** | Socket `0600` em diretório `0700` do próprio usuário (recusa *symlinks* e donos diferentes), segredo HMAC comparado com `hash_equals`, mensagens limitadas, ambiente mínimo, credenciais por pipe. |

### 6.2 Onde fica a chave de criptografia

Ordem de busca: constante `CNM_ENCRYPTION_KEY` → arquivo `CNM_KEY_FILE` → `wp-content/cnm-secrets/encryption-key.php` (gerado na ativação).

* **Produção:** use `CNM_ENCRYPTION_KEY` no `wp-config.php` (ou `CNM_KEY_FILE` apontando para fora do *document root*).
* O arquivo gerado é um PHP que apenas retorna a chave (executado por HTTP, não imprime nada) e vem com `.htaccess` — **que só protege o Apache**. No **nginx** bloqueie o caminho:
  ```nginx
  location ^~ /wp-content/cnm-secrets/ { deny all; return 404; }
  ```
* **Faça backup da chave separadamente do banco.** Sem ela as credenciais guardadas não podem ser lidas e precisam ser informadas de novo.

### 6.3 Política de comandos (camada adicional, não a definitiva)

Cada linha é classificada por perfil (somente leitura / config / admin) antes de chegar ao equipamento:

* Linha com caracteres de controle (CR/LF/ESC…), `?` embutido, UTF-8 inválido ou > 500 caracteres é recusada.
* Somente leitura: `show`, `ping`, `traceroute`, `enable`/`disable`/`exit`, `terminal length|width|monitor|history|no`. `show running-config`, `startup-config`, `snmp`, `crypto`, `tech-support`… exigem `cnm_view_config`.
* Filtros de saída (`| …`) limitados a `begin`, `include`, `exclude`, `section`, `count` (`redirect`/`append`/`tee` gravam em arquivos ou na rede).
* Config: `configure terminal`, comandos de configuração, `write memory`, alguns `clear`; **negados** `username`, `enable`, `aaa`, `tacacs`, `radius`, `privilege`, `archive`, `crypto`, `line`, `tclsh`, `boot`, `license`… (somente admin).
* `do <comando>` dentro de `config` passa pela mesma política do modo exec. Modos ROMMON/diagnóstico só para admin. Abreviações do IOS (`sh`, `conf t`, `wr`) são reconhecidas com prefixo mínimo.
* Todo comando bloqueado ou executado é auditado.

> **Importante:** a política é *best-effort* no lado do WordPress. O IOS aceita muitas abreviações, aliases e recursos que nenhuma lista externa cobre por completo. **A autorização definitiva precisa existir no equipamento** (privilege level, *parser views*, AAA/TACACS+ com autorização por comando). Use um usuário SSH com o menor privilégio possível.

---

## 7. Configurações (Cisco NM → Configurações)

| Opção | Padrão | Faixa | Descrição |
|---|---|---|---|
| Sessões por usuário | 3 | 1–20 | Simultâneas |
| Sessões por equipamento | 3 | 1–10 | Respeite o limite de *vty* do IOS (normalmente 5) |
| Sessões globais | 25 | 1–200 | |
| Timeout de inatividade | 900 s | 60–86400 | Sem entrada do usuário |
| Tempo máximo de sessão | 28800 s | 300–172800 | |
| Abandono | 120 s | 30–900 | Sem o navegador consultando a saída |
| Espera do long-poll | 8 s | 2–20 | Veja §10 (PHP-FPM/proxy) |
| Anel de saída | 512 KiB | 64 KiB–4 MiB | Reaplicado ao recarregar a página |
| Colunas × linhas | 120 × 40 | 80–250 × 24–80 | Fixas ao abrir a sessão |
| Binário do PHP CLI | automático | nome `php*` | Detecta `/usr/bin/php`, `php8.x`, Remi, cPanel… |
| Diretório de execução | automático | — | Sockets/estado; padrão: `sys_get_temp_dir()/cnm-<hash>` (0700) |
| Intervalo de monitoramento | 5 min | 1–1440 | |
| Retenção de monitoramento / logs | 30 / 90 dias | 1–365 / 7–730 | |
| Falhas de autenticação / janela / bloqueio | 5 / 900 s / 900 s | | Por equipamento |
| IPs autorizados / destinos autorizados / proxies confiáveis | vazio | IP ou CIDR | Vazio = sem restrição |
| Remover dados ao desinstalar | desligado | | Veja §11 |

Constantes opcionais no `wp-config.php`: `CNM_ENCRYPTION_KEY`, `CNM_KEY_FILE`, `CNM_RUNTIME_DIR`.

---

## 8. Banco de dados

Criado/atualizado por `dbDelta` (datas em UTC):

| Tabela | Conteúdo |
|---|---|
| `{prefix}cisco_routers` | Equipamentos: dados de conexão, **credenciais cifradas**, fingerprint fixado, estado do último teste |
| `{prefix}cisco_sessions` | Metadados de sessões (hash do token, usuário, equipamento, status, PID, IP, tempos) |
| `{prefix}cisco_logs` | Auditoria |
| `{prefix}cisco_monitoring` | Séries de CPU, memória, uptime e interfaces |
| `{prefix}cisco_favorites` | Comandos favoritos (por usuário ou compartilhados) |

Não há tabelas, *options* ou *transients* com objetos de conexão SSH.

---

## 9. API REST (`/wp-json/cisco-nm/v1`)

Autenticação por cookie do WordPress + `X-WP-Nonce`; toda rota exige login, IP autorizado e a capability indicada. Respostas com `Cache-Control: no-store`.

| Método e rota | Capability |
|---|---|
| `GET /devices` | `cnm_view` (sem usuário/notas para quem não gerencia) |
| `POST /devices/{id}/test` · `POST /devices/{id}/trust` | `cnm_manage_devices` |
| `GET /devices/{id}/query/{kind}` | `cnm_view` (`running_config`/`startup_config`: `cnm_view_config`) |
| `GET /dashboard` · `GET /monitoring/{id}` | `cnm_view` |
| `POST /monitoring/{id}/collect` | `cnm_manage_devices` |
| `GET /favorites` | `cnm_terminal` |
| `GET /sessions` · `POST /sessions` | `cnm_terminal` |
| `GET /sessions/{token}/output` · `POST /sessions/{token}/input` · `DELETE /sessions/{token}` | `cnm_terminal` **e** ser o dono da sessão |

Nenhuma resposta contém credenciais. `POST /sessions` recebe apenas `router_id` (e dimensões opcionais).

---

## 10. Operação

### WP-Cron

* `cnm_cron_monitor` (intervalo configurável): coleta CPU/memória/uptime/interfaces dos equipamentos com monitoramento ligado e chave de host confiada.
* `cnm_cron_housekeeping` (5 min): encerra sessões órfãs, apaga arquivos de execução antigos e aplica a retenção de logs/monitoramento.

O WP-Cron só roda quando há visitas. Em produção prefira o cron do sistema:

```php
// wp-config.php
define('DISABLE_WP_CRON', true);
```
```cron
*/5 * * * * cd /var/www/html && wp cron event run --due-now >/dev/null 2>&1
```

### Long-poll, PHP-FPM e proxies

Cada terminal aberto mantém **uma requisição de leitura pendente por até "Espera do long-poll" segundos** (padrão 8 s). Dimensione `pm.max_children` para o número de terminais simultâneos e garanta que o proxy reverso/nginx tenha `fastcgi_read_timeout`/`proxy_read_timeout` **maiores** que esse valor, sem *buffering* de respostas da rota `/wp-json/cisco-nm/`.

---

## 11. Desinstalação

* **Desativar** encerra todas as sessões SSH vivas e remove os agendamentos; os dados ficam.
* **Excluir** o plugin sempre encerra sessões e agendamentos. Só apaga dados (tabelas, opções, capabilities, arquivos de execução e a chave **gerada**) se *Remover dados ao desinstalar* estiver marcado. Uma chave definida em `wp-config.php` nunca é tocada.

---

## 12. Estrutura de diretórios

```
cisco-network-manager/
├── cisco-network-manager.php        # cabeçalho, constantes, boot
├── uninstall.php
├── bin/session-worker.php           # worker de sessão (somente PHP CLI)
├── includes/                        # namespace CiscoNM (PSR-4)
│   ├── Autoloader.php  Plugin.php  Activator.php  Deactivator.php
│   ├── Admin/      # Menu, Assets, Actions (admin-post), Notices, View
│   ├── Rest/       # Sessions, Devices, Query, Monitoring, Favorites
│   ├── Services/   # DeviceService, SessionManager, QueryService, Monitor, Logger
│   ├── Session/    # Worker, IpcClient, Launcher   (sem WordPress)
│   ├── Ssh/        # Connection, CliSession, CommandPolicy, LineEmulator, PromptDetector
│   ├── Parsers/    # CiscoParser (version, inventory, interfaces, rotas, CPU/mem, CDP/LLDP, VLAN)
│   ├── Database/   # Schema + repositórios
│   └── Support/    # Crypto, Redactor, Capabilities, Settings, IpGuard, RateLimiter, Runtime, Requirements, Lock
├── templates/                       # telas de administração
├── assets/{js,css,vendor}/          # terminal.js, line-editor.js, … + xterm.js 5 e Chart.js 4.4.4 (MIT)
└── languages/
```

`Session/`, `Ssh/`, `Parsers/` e `Support/{Redactor,Crypto…}` não dependem do WordPress: o mesmo código roda no worker CLI.

---

## 13. Testes

Os testes ficam no pacote separado `cisco-network-manager-tests.zip` (não vão para produção; a ponte de teste **não autentica ninguém**). Extraia a pasta `tests/` na raiz do plugin.

```bash
php tests/run.php                       # unitários: política, parsers, emulador, redator, configurações, IP
bash tests/e2e/setup-sshd.sh            # sshd local 127.0.0.1:2222 com uma CLI de teste (root + openssh-server + php-ssh2)
php tests/e2e/worker.php                # worker real contra SSH real
npm i @xterm/headless@5.5.0 jsdom@24    # em qualquer pasta; use NODE_PATH
node tests/js/line-editor.test.js       # editor de linha contra um emulador xterm real
node tests/js/terminal.integration.test.js   # terminal.js + xterm + ponte HTTP + worker + sshd
python3 tests/wp/smoke_http.py          # WordPress real + MariaDB: ativação, REST (cookie+nonce), telas, IDOR, política, destinos, logs
```

Resultado da última execução: 219 unitários, 64 do worker, 119 do editor de linha, 81 de integração do terminal e 117 verificações do smoke test em WordPress 6.8.3 + MariaDB 10.11 (ativação/desativação/desinstalação nos dois modos, tabelas, capabilities, cron, chave, 13 telas, REST com cookie + nonce, CSRF, IDOR entre usuários, revogação de permissões no meio da sessão, host key antes de autenticar, destinos autorizados, ausência de segredos em HTML/API/logs/banco). O `WP_DEBUG` ficou ligado durante o smoke test: nenhum aviso, *notice* ou *deprecated* do plugin.

> **Honestidade sobre a cobertura:** os testes ponta a ponta (worker, terminal e smoke em WordPress) rodam contra um **OpenSSH local executando uma CLI de teste** que imita o *comportamento* do IOS (prompts, `?`, `--More--`, `[confirm]`, `Password:`); **não foram executados contra equipamentos Cisco reais**. Antes de usar em produção, valide com um equipamento de laboratório (prompts personalizados, banners, paginação, perfil `legacy`, AAA).

---

## 14. Limitações conhecidas

* A extensão `ssh2` do PHP só expõe fingerprints **MD5/SHA-1** da chave de host (não SHA-256) e **não** suporta *keyboard-interactive*. Equipamentos que exigem só keyboard-interactive não são suportados.
* Chaves privadas: RSA/ECDSA têm a chave pública derivada automaticamente; para Ed25519/formato OpenSSH informe também a chave pública.
* O tamanho do terminal (colunas × linhas) é fixado ao abrir a sessão (mínimo 80×24); não há redimensionamento dinâmico.
* A política de comandos é *best-effort* (veja §6.3); `?` digitado não pode ser enviado literalmente (é sempre ajuda), e `?` colado é descartado. Ctrl+Z e Ctrl+D são ignorados.
* O histórico de comandos vive apenas na memória da aba (nunca é gravado).
* Sessões abandonadas (aba fechada) são encerradas após o tempo de abandono; o IOS limita o número de *vty*.
* Cada terminal aberto ocupa uma requisição PHP por até a espera do long-poll (§10).
* Somente Linux/Unix. Em multisite, ative por site (as tabelas são por site; a chave é única da instalação).
* Perfil de compatibilidade `legacy` habilita algoritmos antigos (DH group1, `ssh-dss`, 3DES/CBC) para IOS legado: use só quando necessário.
* A confiabilidade do monitoramento depende do WP-Cron (§10).

---

## 15. Solução de problemas

| Sintoma | Causa provável / solução |
|---|---|
| Aviso "extensão ssh2 ausente" | Instale e habilite no **FPM/Apache e no CLI** (§2); reinicie os serviços. |
| "Extensão SSH2 no PHP CLI" falha em Requisitos | O `php.ini` do CLI difere do FPM. Habilite o módulo no CLI ou informe o binário correto em Configurações. |
| "O worker não respondeu a tempo" | `proc_open` desativado, PHP CLI não executável pelo usuário do servidor web, ou diretório de execução sem permissão 0700. |
| "Caminho do socket longo demais" | Defina um diretório de execução mais curto (`CNM_RUNTIME_DIR=/var/tmp/cnm`). |
| "A chave de host MUDOU" | Equipamento reinstalado **ou possível interceptação**. Confirme o novo fingerprint por canal seguro antes de reconfiar. |
| "Equipamento bloqueado temporariamente" | Falhas de autenticação consecutivas; aguarde o bloqueio ou corrija a credencial. |
| Terminal "trava" atrás de proxy | *Buffering*/timeout do proxy menor que a espera do long-poll (§10). |
| Falha no handshake com IOS antigo | Use o perfil de compatibilidade `legacy` no equipamento. |
| "O endereço … não está na lista de destinos autorizados" | O CIDR do equipamento saiu de *Configurações → Segurança → Destinos autorizados*. |

---

## 16. Créditos e licença

GPL-2.0-or-later. Inclui, sem modificações, **xterm.js** (MIT) e **Chart.js 4.4.4** (MIT) em `assets/vendor/` com suas licenças.
