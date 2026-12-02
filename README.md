<div align="center">

# Cisco Network Manager

**Gerencie roteadores e switches Cisco direto do painel do WordPress — por SSH, usando somente a extensão PHP `ssh2`.**

Terminal web interativo com sessão persistente · consultas · monitoramento · auditoria · controle de acesso

Criado por **Rota Paralela**

![WordPress](https://img.shields.io/badge/WordPress-%E2%89%A5%205.8-21759b?logo=wordpress&logoColor=white)
![PHP](https://img.shields.io/badge/PHP-%E2%89%A5%207.4-777bb4?logo=php&logoColor=white)
![Extensão](https://img.shields.io/badge/ext-ssh2-informational)
![Licença](https://img.shields.io/badge/licen%C3%A7a-GPL--2.0--or--later-blue)
![Versão](https://img.shields.io/badge/vers%C3%A3o-1.0.0-success)

<!-- 📸 PRINT PRINCIPAL: terminal aberto num equipamento (largura total).
<img src="docs/screenshots/hero.png" alt="Terminal web do Cisco Network Manager conectado a um roteador" width="900">
-->
</div>

---

## Por que existe

Plugins de gerenciamento de rede costumam depender de um servidor intermediário (gateway SSH, API em Python, Netmiko…). Este não: o próprio PHP do servidor WordPress abre as conexões SSH, sem nenhum componente extra para instalar, expor ou manter.

- ✅ Sem servidor Linux intermediário, FastAPI, Python, Netmiko, Paramiko ou gateway externo
- ✅ Terminal real: o prompt, o modo (`>`, `#`, `(config)#`), `?`, Tab, abreviações e paginação vêm do equipamento — nada é simulado
- ✅ Credenciais cifradas, chave de host fixada, auditoria sem segredos

---

## Recursos

| Recurso | Descrição |
|---|---|
| 🖥️ **Terminal web** | xterm.js só exibe; visual de console/PuTTY, histórico ↑/↓, Ctrl+C, `?` e Tab consultam o equipamento, `--More--`, `[confirm]`, senhas sem eco, limpar/desconectar/reconectar, retomada ao recarregar a página |
| 🗂️ **Equipamentos** | Cadastro, teste de conexão, fixação da chave de host, perfil `legacy` para IOS antigo |
| 🔎 **Consultas** | Informações, interfaces, rotas, CPU/memória, CDP/LLDP, VLANs, running/startup-config — saída real + tabela interpretada |
| 📈 **Monitoramento** | WP-Cron coleta CPU, memória, uptime e interfaces; gráficos e histórico |
| 👥 **Sessões** | Limites por usuário/equipamento/global, expiração por inatividade, encerramento administrativo |
| ⭐ **Favoritos** | Comandos frequentes, executados pela mesma política de comandos |
| 🧾 **Auditoria** | Filtro por período e usuário, atualização ao vivo e exportação CSV/PDF com segredos mascarados |

---

## Capturas de tela

> Substitua cada placeholder por um print em `docs/screenshots/` (PNG, ~1600 px de largura recomendado).
> Dica: use dados de laboratório e oculte IPs/hostnames reais.

### Painel

<!-- 📸 Painel: cartões (online/offline), gráficos, alertas e últimas operações -->
<img src="docs/screenshots/dashboard.png" alt="Painel com totais, gráficos e alertas" width="900">

### Terminal interativo

<table>
<tr>
<td width="50%">
<!-- 📸 Terminal: prompt privilegiado e saída de "show ip interface brief" -->
<img src="docs/screenshots/terminal-show.png" alt="Saída de comando show no terminal">
<sub>Saída real do equipamento, com o prompt dinâmico.</sub>
</td>
<td width="50%">
<!-- 📸 Terminal: modo (config)# com ajuda "?" aberta -->
<img src="docs/screenshots/terminal-help.png" alt="Ajuda contextual com ? no modo de configuração">
<sub><code>?</code> e Tab são perguntas reais ao IOS.</sub>
</td>
</tr>
<tr>
<td width="50%">
<!-- 📸 Terminal: paginação --More-- -->
<img src="docs/screenshots/terminal-more.png" alt="Paginação --More--">
<sub>Paginação <code>--More--</code> tratada pelo terminal.</sub>
</td>
<td width="50%">
<!-- 📸 Terminal: comando bloqueado pela política (mensagem vermelha) -->
<img src="docs/screenshots/terminal-blocked.png" alt="Comando bloqueado pela política de permissões">
<sub>Política por perfil: leitura, configuração, administração.</sub>
</td>
</tr>
</table>

### Equipamentos e chave de host

<table>
<tr>
<td width="50%">
<!-- 📸 Lista de equipamentos com selos online/offline e botão "Testar conexão" -->
<img src="docs/screenshots/devices.png" alt="Lista de equipamentos">
</td>
<td width="50%">
<!-- 📸 Teste de conexão mostrando o fingerprint e o botão "Confiar nesta chave" -->
<img src="docs/screenshots/hostkey.png" alt="Confirmação da chave de host SSH">
<sub>Nenhuma credencial é enviada antes de você confirmar o fingerprint.</sub>
</td>
</tr>
</table>

### Consultas e monitoramento

<table>
<tr>
<td width="50%">
<!-- 📸 Consultas: interfaces ou rotas em tabela -->
<img src="docs/screenshots/queries.png" alt="Consulta de interfaces em tabela">
</td>
<td width="50%">
<!-- 📸 Monitoramento: gráficos de CPU e memória -->
<img src="docs/screenshots/monitoring.png" alt="Gráficos de CPU e memória">
</td>
</tr>
</table>

### Sessões, logs e configurações

<table>
<tr>
<td width="33%">
<!-- 📸 Sessões ativas com botão de encerrar -->
<img src="docs/screenshots/sessions.png" alt="Sessões ativas">
</td>
<td width="33%">
<!-- 📸 Logs de auditoria -->
<img src="docs/screenshots/logs.png" alt="Logs de auditoria">
</td>
<td width="33%">
<!-- 📸 Configurações → Permissões (matriz papel × capability) -->
<img src="docs/screenshots/permissions.png" alt="Matriz de permissões">
</td>
</tr>
</table>

---

## Como funciona

Requisições HTTP do PHP são curtas e independentes; uma conexão SSH precisa continuar viva entre uma tecla e outra. Em vez de guardar o recurso SSH em banco ou transient (impossível), cada sessão de terminal é um processo PHP CLI que mantém `ssh2_connect` + `ssh2_shell` e escuta num socket Unix local (nunca exposto à rede).

```text
Navegador ──HTTPS──▶ REST cisco-nm/v1 ──IPC (socket Unix 0600)──▶ Worker PHP CLI ──ssh2──▶ Cisco IOS
xterm.js              cookie + nonce,        HMAC, dir. 0700        anel de saída,
(só exibe)            capability, dono       credenciais por pipe   política por linha, auditoria
```

O navegador conhece apenas um token de sessão (256 bits); o banco guarda só o hash.
A linha é editada no navegador e validada no servidor exatamente como será enviada.

Detalhes completos no [README do plugin](README.md).

---

## Instalação rápida

Requisitos: PHP ≥ 7.4 (testado em 8.3) em Linux/Unix, WordPress ≥ 5.8, extensões `ssh2` e `sodium`, `proc_open` habilitado, HTTPS.

> A extensão `ssh2` precisa estar no PHP do **servidor web e no PHP CLI** (o worker roda no CLI).

```bash
# Debian / Ubuntu
sudo apt install php-ssh2 && sudo systemctl restart php8.3-fpm apache2
```

1. Baixe `cisco-network-manager.zip` (aba Releases).
2. No WordPress, acesse **Plugins → Adicionar novo → Enviar plugin** e ative-o.
3. A ativação gera automaticamente a chave em `wp-content/cnm-secrets/encryption-key.php`, fora do banco de dados. Em produção, prefira definir a chave no `wp-config.php` (o plugin não altera esse arquivo):

   ```php
   // php -r 'echo base64_encode(random_bytes(32)), PHP_EOL;'
   define('CNM_ENCRYPTION_KEY', 'COLE-AQUI');
   ```

4. Acesse **Cisco NM → Equipamentos → Adicionar**, clique em **Testar conexão** e confirme o fingerprint.
5. Acesse **Cisco NM → Terminal**.

No equipamento, prefira um usuário dedicado de menor privilégio e `transport input ssh` nas linhas VTY.

---

## Segurança

| Tema | Como é tratado |
|---|---|
| Credenciais | Cifradas (libsodium), chave fora do banco; nunca vão para JS, HTML, API ou logs |
| Chave de host | Fingerprint fixado; primeiro contato só por confirmação explícita; mudança = conexão recusada antes de enviar credenciais |
| IP do equipamento | O navegador referencia equipamentos só por id; destinos autorizados (CIDR) revalidados a cada conexão |
| Isolamento | Cada usuário só acessa as próprias sessões; encerrar sessões alheias exige capability administrativa |
| Web | Nonces + capabilities, SQL preparado, saída escapada, nada de `innerHTML` |
| Abuso | Bloqueio por falhas de autenticação, limites de sessões, timeout de inatividade, restrição opcional por IP |
| Auditoria | Comandos com segredos mascarados; senhas digitadas nunca registradas |

> ⚠️ A política de comandos do plugin é uma camada adicional (*best-effort*). A autorização definitiva deve existir no equipamento (privilege level, AAA/TACACS+).

---

## Limitações conhecidas

- A extensão `ssh2` só expõe fingerprints MD5/SHA-1 e não suporta keyboard-interactive.
- Tamanho do terminal fixado ao abrir a sessão; somente Linux/Unix.
- Cada terminal aberto ocupa uma requisição PHP por até a espera do long-poll (padrão 8 s).
- Validado contra OpenSSH local com uma CLI de teste que imita o IOS — ainda não contra equipamentos Cisco reais. Teste em laboratório antes de produção.

Lista completa e solução de problemas no [README do plugin](README.md).

---

## Testes

O repositório não contém suíte PHPUnit, testes JavaScript ou scripts de integração automatizados. Para conferir a sintaxe PHP:

```bash
find . -name '*.php' -not -path './assets/vendor/*' -print0 | xargs -0 -n1 php -l
```

Na instalação, confira **Cisco NM → Configurações → Requisitos** e valide as telas, endpoints REST e conexões de laboratório afetados. A auditoria usa o pacote Composer `datatables/datatables`; Bootstrap continua sendo fornecido por `twbs/bootstrap`. Os pacotes são instalados no diretório pai do plugin com `composer require datatables/datatables twbs/bootstrap:^5.2.3`.

---

## Estrutura

```text
cisco-network-manager/
├── cisco-network-manager.php   uninstall.php   README.md
├── bin/session-worker.php      # worker (somente PHP CLI)
├── includes/                   # Admin · Rest · Services · Session · Ssh · Parsers · Database · Support
├── templates/                  # telas de administração
└── assets/                     # js · css · vendor (xterm.js, Chart.js)
```

---

## Contribuindo

Issues e PRs são bem-vindos — especialmente relatos de testes em equipamentos reais (modelo, versão do IOS/IOS-XE, o que funcionou e o que não funcionou).

## Licença

GPL-2.0-or-later. Inclui xterm.js e Chart.js (MIT) em `assets/vendor/`.
