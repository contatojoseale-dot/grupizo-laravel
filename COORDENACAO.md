# Coordenação entre agentes

Quadro compartilhado entre as IAs que trabalham neste repositório. As regras estão em [AGENTS.md](AGENTS.md). Leia
tudo antes de começar e atualize ao parar.

## Estado atual

- **Etapa:** concluídas a 2 (Login, conta e equipe), a 3 (Configurações e clientes), a 4 (Contatos e Lista de
  Bloqueio, domínio e telas) e a 6 (Grupos e Comunidades, domínio e telas). Da etapa 5, a tela de Números está na `main` e a central de Contas também; a tela de Workers e as APIs do worker externo completam a etapa 5. Integrados também os domínios da 5
  (WhatsApp, conector e workers) e da 10 (Relatórios e PDF); as telas da 10 também.
- **Próximo passo:** telas da etapa 7 (Campanhas; o domínio já está na `main`),
  8 (Automações), 9 (MCP) e 11 (troca na VPS).
- **Qualidade atual (`main`):** CI 100% verde no GitHub Actions (PHP 8.4 + PostgreSQL 17 + Redis 7 + Node 22).
  - Larastan nível 6 sem baseline (`0` erros).
  - PHP CS Fixer PSR-12 (`0` desvios em `app`, `bootstrap`, `config`, `database`, `lang`, `routes` e `tests`).
  - 147 testes PHPUnit (1.836 asserções) cobrindo **88,66%** das linhas de `app/` (6455/7281; piso mínimo do CI em **70%**).
  - 42 arquivos de tradução em `lang/{pt_BR,en_US,es_ES}` com paridade total entre os 3 idiomas.
  - 17 testes unitários e 14 scripts de integração isolados (`unshare --net`) do conector WhatsApp passando no CI.
- **Repositório de referência:** `contatojoseale-dot/grupizo` (pasta local `D:\codigo\grupizo-selfhost-phase2-installer`,
  branch `codex/selfhost-phase2-installer`). Continua rodando na VPS até a troca. Fica congelado: só recebe correções.

## Em andamento

Uma linha por tarefa reivindicada. Remova a sua quando terminar.

| Agente | Desde | Branch | Área ou arquivos | Objetivo |
|---|---|---|---|---|
| Claude Code | 2026-11-25 04:10 | `claude/busy-hamilton-xjna5f` | configs do Laravel Boost (`boost.json`, `.mcp.json`, guidelines) | Parado: falta só `php artisan boost:install` (ver Diário de 2026-11-25 05:00) |
| Claude Code | 2026-11-25 05:10 | `claude/busy-hamilton-xjna5f` | `docs/arquitetura/` (depois, as etapas aprovadas do plano) | Auditoria de arquitetura entregue; aguardando aprovação antes de mexer em código |

## Perguntas abertas

Perguntas que só a pessoa pode responder. Quem resolver, registra a resposta e move para o Diário.

- **Claude Code, 2026-11-25 05:10:** aprovação do plano de `docs/arquitetura/auditoria-2026-11-25.md` (seção 6):
  quais etapas seguir; como o original executa automações, aprovações do MCP, workflows e domínios (não há executor
  no Laravel); o que fazer com as classes de e-mail sem tela; onde registrar os padrões (`AGENTS.md` sugerido).

## Diário

Entradas novas no topo. Escreva para outra IA que nunca viu a conversa.

### 2026-11-25 05:10: Claude Code (branch `claude/busy-hamilton-xjna5f`)

- **Pedido da pessoa:** auditoria completa de arquitetura, sem alterar código antes de aprovar o plano.
- **Feito:** `docs/arquitetura/auditoria-2026-11-25.md` com diagnóstico, gravidade, riscos, arquitetura proposta e
  plano em 13 etapas. Nenhum arquivo de código mudou.
- **Achado mais grave (leia antes de mexer em automações ou no MCP):** `AutomationEngine`, `McpApprovedExecution::
  processOne` e mais 19 `processOne` de workflows não têm chamador em produção; não há worker para eles nem tarefas
  agendadas (`routes/console.php` vazio). O `queue-worker` e o `scheduler` do `compose.vps.yaml` não têm o que fazer.
  Confirmar no original antes de portar.
- **Outros pontos:** 61 testes fora do Larastan (`phpstan.neon`); 877 `app(X::class)` no domínio; sidebar e
  settings-nav recalculam `ensureForUser` no Blade; predicado `effective_client_access` copiado 150 vezes;
  `Groups/CommunityCreationService` e `CommunityImportService` sem uso e duplicados.
- **Como foi medido:** jscpd (saúde 43 D, 9,86% de duplicação), tokenizer do PHP para tamanho de métodos, grafo de
  dependências por `use`, busca de consultas em laços. Larastan pelo CI (execução 257 verde); Boost não instalado
  (rede da sessão).
- **Próximo passo:** esperar a resposta da pessoa (Perguntas abertas). Depois, a etapa 0 (rede de segurança).

### 2026-11-25 05:00: Claude Code (branch `claude/busy-hamilton-xjna5f`)

- **Pedido da pessoa:** instalar `laravel/boost` (dev) e rodar `boost:install`; skills `laravel-specialist`
  (jeffallan/claude-skills) e `kucherenko/jscpd`; rodar `npx jscpd app`; instalar Larastan.
- **Feito:**
  - `267ee14` skills copiadas (não link, por causa do Windows) em `.claude/skills` e `.agents/skills`, com
    `skills-lock.json`. O pacote do jscpd traz 5 skills: `jscpd`, `dry-refactoring`, `codebase-refactoring`,
    `code-migration`, `compare-codebases`. Conteúdo lido antes do commit.
  - `laravel/boost ^2.10` (v2.10.4) em `require-dev`; o lock acrescenta só `laravel/boost`, `laravel/mcp`,
    `laravel/roster` e `symfony/yaml`. `composer validate` ok.
  - Larastan já estava (`larastan/larastan ^3.0`); nada a fazer.
- **jscpd em `app`:** 701 clones, 5.887 linhas (9,86%). Maiores: dentro de `WhatsApp/WhatsAppConnector.php` (264),
  dentro de `Campaigns/CampaignRepository.php` (196), `Mcp/McpScheduleEditTools` x `McpScheduleRouteTools` (170),
  dentro de `Mcp/McpWriteTools.php` (161), `McpCampaignBroadcastTools` x `McpPollSendTools` (134),
  `McpCommunityTextSendTools` x `McpDirectMessageTools` (125). Parte vem do original (regra de copiar lógica difícil);
  refatorar só com teste da versão copiada passando.
- **Onde parou:** `php artisan boost:install` não rodou. O proxy desta sessão na nuvem responde 403 a qualquer
  repositório do GitHub fora de `grupizo-laravel`, então o `composer install` não baixa os pacotes (sem `vendor/`).
  Pela mesma razão, testes, Larastan e PSR-12 não rodaram localmente; o CI do push confere.
- **Próximo passo:** numa máquina com acesso ao GitHub, `composer install` e `php artisan boost:install`
  (escolher Claude Code e Codex), revisar os arquivos gerados e commitar.

### 2026-11-25 03:39: Claude Code (branch `claude/admiring-galileo-gxz1s2`)

- **Pedido da pessoa:** auditoria visual com as skills `impeccable` e `frontend-design`, sem mudar a identidade
  (cores, fontes, logo, brilhos). PR #39 (ícones Lucide) mesclado antes de começar.
- **Feito:** `c29550f` login em um grid só (cabeçalho em subgrid, texto e painel com o mesmo centro, idioma fora do
  `position: fixed`); `4c6c57a` container comum do painel com tokens em `components/dashboard-shell.css`
  (`--page-max-width`, `--page-gutter`, `--page-pad-*`, `--page-title-*`) e regra única para o `main` de 10 telas;
  regras de container das páginas removidas; menu em trilho até 960px (CSS, `client-context.css` e os três JS);
  grades por `auto-fill` em Campanhas, Comunidades e filtros.
- **Regra para quem mexer em tela do painel:** não defina largura, margem lateral ou padding no `main` da página nem
  `max-width` + `margin: auto` em blocos internos; use os tokens. O título da página vem da regra comum.
- **Validado:** Playwright em 1920, 1440, 1280, 1024, 768 e 375px em 13 telas e na campanha de demonstração. Conteúdo
  começa no mesmo x em todas as telas por largura (antes até 6 posições), nenhum estouro horizontal (antes Grupos em
  375 e Campanhas em 1024). Detector do impeccable no login: 16 para 5 achados (os restantes são os brilhos da
  identidade e o aviso de reCAPTCHA de desenvolvimento). Suíte com 577 testes, Larastan e PSR-12 sem erros.
- **Não feito (anotado):** `public/assets/css/pages/setup.css` não é usado por nenhuma view; regras antigas de
  `.community-instance-list ol` e `.settings-main` ficam sobrescritas em `campaign.css`/`settings.css` (já eram);
  detector aponta barras laterais coloridas e Arial no PDF do relatório, fora do escopo.

### 2026-11-25 02:55: Claude Code (branch `claude/admiring-galileo-gxz1s2`)

- **Feito, a pedido da pessoa:** PR #38 (textos e visual) mesclado. Em seguida, `mallardduck/blade-lucide-icons`
  instalado e os 120 `<svg>` soltos das views trocados por `<x-lucide-…>` (`f927432`). Nos arrays PHP de ícones
  (`components/sidebar.blade.php`, `components/settings-nav.blade.php`) o formato é `svg('lucide-…', '', [...])->toHtml()`.
  O tamanho e a cor continuam no CSS do projeto; não há Tailwind.
- **Detalhes:** olho da senha com `eye`/`eye-off` alternados por CSS (`.settings-eye-open`/`.settings-eye-closed`).
  Engrenagens e ícones das ações rápidas que vinham de máscara CSS também viraram Lucide; os sete arquivos de
  `public/assets/icons/*.svg` e `AssetVersion::projectIconSvg` saíram. Ficaram fora: `graph-edges` do editor e
  três ícones com desenho vindo de dados (`$progressIcons`, `$resultIcon`, `iconPath($scope)`).
- **Testado:** 572 testes antes do commit, mais `InterfaceIconsTest` (2 novos); Larastan e PSR-12 sem erros. Prints
  de antes e depois de 14 telas, com o olho da senha clicado nos dois estados.
- **Atenção para quem mexer em ícone:** use o componente Lucide; não volte a desenhar SVG nas views. A skill
  `better-icons` busca ícones em `api.iconify.design`, que a rede da sessão na nuvem bloqueia; a lista local está em
  `vendor/mallardduck/blade-lucide-icons/resources/svg/icons`.

### 2026-11-25 02:32: Claude Code (branch `claude/admiring-galileo-gxz1s2`)

- **Pedido da pessoa:** melhorar os textos e o visual do painel com as skills `unslop-ui` (felipebasurto/unslop-ui)
  e `copywriting` (coreyhaines31/marketingskills). Isso libera, só para este trabalho, a regra de "design idêntico".
- **Feito (3 commits, sem mudança de lógica):**
  - `c50887d` bug: os cartões do painel inicial apontavam para `#`; agora levam a Números, Campanhas e Automações,
    como no original. Teste em `HomeAndPreferencesTest`.
  - `6484908` textos e enfeites: 74 rótulos `dashboard-kicker` removidos (ficaram 17 de propósito: etapas, os que o
    JS troca, progresso de operação, "Números do cliente" e "Conectar WhatsApp"); títulos-slogan trocados pelo nome da
    tela; "workflow" e "fluxo" viram "automação" nos três idiomas; sem travessões; sem setas em links internos;
    sem ícones decorativos em indicadores, estados vazios e cabeçalhos de cartão; tela do MCP desligado explica como
    ligar; texto do login reescrito. Chaves sem uso saíram de `lang/{pt_BR,en_US,es_ES}` (paridade mantida).
  - `682fcbc` CSS: pesos 800/900 viram 600; sem efeito de "subir" no hover; botões principais com cor sólida;
    Automações com a mesma margem das outras páginas (antes encostava na barra lateral).
- **Testado:** suíte completa com 571 testes (4.406 asserções) verde antes do commit; Larastan e PSR-12 sem
  erros. Prints de antes e depois de 23 telas no ambiente local, incluindo uma campanha de demonstração.
- **Não feito (fica como tarefa):** espaçamentos fora da escala (U18), que são centenas de valores soltos no CSS;
  degradês de fundo das superfícies; os diálogos da tela da campanha só foram revistos pelos rótulos e títulos.
- **Atenção:** existem `tests/Feature/HealthTest.php` (meu) e `tests/Feature/HealthEndpointTest.php` (do Codex) para o
  mesmo `/health.php`; vale juntar num só.

### 2026-11-23 18:40: Codex (branch `codex/etapa-10-email-integration`)

- **Feito:** os três itens da passagem do #27: comando e serviço de consumo da fila de e-mail; recuperação
  de senha com modelo e enfileiramento cifrado, atômico com a emissão do token; rota pública stateless para
  imagens cadastradas no storage legado, com tipo e caminho conferidos.
- **Validado:** 85 testes de e-mail, 398 na suíte completa, 3.401 asserções e cobertura 71,28%. Docker Compose,
  PostgreSQL 17.11, Redis 7.4.12, migrations, Larastan e PSR-12 verificados em ambiente isolado.
- **Limites:** sem envio externo, deploy ou execução do serviço operacional. PRs #25 e #27 ficaram intactos;
  a troca na VPS continua sendo uma etapa separada.

### 2026-11-23 18:14: Codex (branch `codex/etapa-10-email-queue-overview`)

- **Feito:** resumo administrativo de configuração, atividade do worker e métricas agregadas. Mantém os
  estados da referência e não devolve credenciais ou detalhes internos do worker.
- **Validado:** PostgreSQL 17.11 e Redis 7.4.12 descartáveis na VPS; 80 testes de e-mail e 393 testes completos,
  3.346 asserções, 71,21% de cobertura. Migrations, Larastan e PSR-12 aprovados.
- **Limites:** resumo disponível no domínio, sem rota, ativação de worker, envio real ou deploy.

### 2026-11-23 15:19: Codex (branch `codex/etapa-10-email-queue-overview`)

- **Ponto de parada:** PRs #32 a #35 integrados. CI do #35: 390 testes, 3.333 asserções e 71,18% de cobertura.
- **Em andamento:** `EmailQueueOverview` e `EmailQueueOverviewTest` implementados na worktree dedicada,
  sem commit de código. Sintaxe e PSR-12 dos dois arquivos passaram; falta rodar regressão em ambiente isolado.
- **Próximo passo:** validar os estados de configuração, presença do worker e falhas, sem ativar transporte,
  criar rotas ou publicar a aplicação.

### 2026-11-23 15:16: Codex (branch `codex/etapa-10-email-delivery-history`)

- **Feito:** histórico limitado de entregas e tentativas para o administrador da instalação. A consulta não
  lê destinatários, assuntos, conteúdo cifrado, tokens de reserva ou erros brutos do provedor.
- **Validado:** 74 testes de e-mail; 387 testes, 3.312 asserções, 71,15% de cobertura na VPS isolada antes
  do merge da retentativa administrativa. Larastan, PSR-12 e migrations passaram.
- **Próximo passo:** resumo administrativo do estado da fila; sem rota, consumidor ativo, envio ou deploy.

### 2026-11-23 15:09: Codex (branch `codex/etapa-10-email-manual-retry`)

- **Feito:** só o administrador da instalação pode recolocar na fila uma falha comprovada, sem conteúdo sensível
  e sem registro de aceite. Estado, chave de idempotência e auditoria são atômicos; não há envio nesta operação.
- **Validado:** PostgreSQL 17.11 isolado, 64 testes de e-mail, 377 testes completos, 3.248 asserções, cobertura
  71,04%, Larastan, PSR-12 e migrations. Esses testes antecedem o merge de SMTP e métricas; o CI valida a combinação.
- **Próximo passo:** histórico administrativo com autorização, leitura limitada e sem conteúdo cifrado ou tokens.
  Nenhuma rota, operação real, agendamento ou deploy foi ativado.

### 2026-11-23 09:25: Claude Code (branch `claude/admiring-galileo-gxz1s2`)

- **Passagem para o Codex:** a pessoa vai seguir com o Codex. Minha parte (Etapas 7, 8 e 9) está completa no
  PR #27, com CI verde no `2b75c6c`. Ordem de merge: #25 (domínio do MCP) e depois #27. Se o `COORDENACAO.md` da
  `main` mudar antes, o #27 volta a ter conflito só nesse arquivo: mantenha as linhas e entradas dos dois lados.
- **O que falta para a troca na VPS (Etapa 11):**
  1. Consumidor da fila de e-mail: equivalente ao `bin/email-worker.php` do original (serviço `email-worker` no
     `compose.vps.yaml`). O SMTP existe em `app/Domain/Email`, mas ainda não está ligado a comando nem agendamento.
  2. Recuperação de senha: `ForgotPasswordController` ainda usa `Mail::raw` com texto puro. O original usa
     `EmailTemplateService::send('account.password_recovery', ...)` (`public/forgot-password.php`, linha 35). É o
     único e-mail que o original manda pelo painel.
  3. `email-asset.php`: imagens dos e-mails (`LocalEmailAssetStorage` no original).
  4. Etapa 11: trocar o sistema na VPS com a pessoa acompanhando. O `/health.php` que o compose e o instalador
     chamam já existe no Laravel (`HealthController`, no #27).
- **Testado:** nada novo desde a entrada das 00:38; CI do #27 verde.

### 2026-11-23 00:58: Codex (branch `codex/etapa-10-email-queue-metrics`)

- **Feito:** métricas agregadas da fila com as mesmas categorias da referência. O intervalo é limitado
  a 1–365 dias e a leitura não devolve destinatários, mensagens ou credenciais.
- **Validado:** PostgreSQL 17.11 em rede interna com 63 testes de e-mail, 376 testes completos, 3.232
  asserções e cobertura 71,03%, antes do merge do adaptador SMTP. CI valida a base combinada.
- **Próximo passo:** retentativa administrativa auditável apenas para falhas comprovadas, em branch separada.
  Não há rota, envio, deploy ou consulta ao banco operacional.

### 2026-11-23 00:52: Codex (branch `codex/etapa-10-email-smtp-transport`)

- **Feito:** adaptador SMTP compõe texto e HTML, respeita TLS obrigatório e a decisão de usar o worker de
  saída. Respostas 4xx/5xx explícitas na conexão direta confirmam rejeição; desconexões e falhas do gateway
  sem confirmação ficam incertas. Falha do worker não dispara nova tentativa direta.
- **Validado:** 70 testes de e-mail; servidor SMTP em loopback conferiu aceite, 451, 550, ausência de resposta
  depois de DATA e bloqueio quando STARTTLS é obrigatório. Gateway validado com worker simulado. Na VPS
  isolada: 383 testes, 3.298 asserções, 71,10% de cobertura; Larastan, PSR-12 e migrations aprovados.
- **Próximo passo:** métricas de fila sem dados individuais. O SMTP não está registrado em consumidor,
  comando ou agendamento; nenhum envio real, deploy ou acesso ao banco operacional.

### 2026-11-23 00:38: Claude Code (branch `claude/admiring-galileo-gxz1s2`)

- **Feito (Etapa 9, telas e endpoints do MCP):** além do servidor `/mcp`, OAuth (`/oauth/*`, `/.well-known/*`) e
  configurações (`/settings/mcp`) commitados antes, entraram:
  - `ca18e67` página de aprovação `/mcp-approval.php` (`McpApprovalController`, `McpApprovalPresenter`, views
    `resources/views/mcp/approval*.blade.php`). Mesmo endereço que `McpApprovals::prepare` envia ao aplicativo.
  - `5c5cc65` download `/mcp-report-pdf.php` (método `reportPdf` no `McpServerController`, sem sessão, token com
    `READ_REPORTS` no cliente).
  - `793fa68` conexão Google `/integrations/google/connect.php` e `callback.php` (`GoogleOAuthController`); o link
    de Configurações > Integrações, que estava `#`, agora aponta para ela.
  - `7b5c85e` `/health.php` (`HealthController`), usado pelo `compose.vps.yaml`, pelo instalador e pelo deploy.
- **Conferido:** comparei todos os `public/*.php` do original com as rotas. Os que faltam no Laravel são:
  `email-asset.php` (área de e-mail do Codex, Etapa 10), `api/password-breach-check.php` (o original não renderiza
  `data-password-check-url` em lugar nenhum, então ninguém chama esse endpoint), `forbidden.php` (coberto por
  `resources/views/errors/403.blade.php`) e `index.php` (rota `home`). O resto existe com outro caminho
  (`/campaigns/*`, `/reports/*`, `/login/two-factor` etc.).
- **Testado:** suíte completa com 535 testes e 4.103 asserções verde; Larastan nível 6 sem erros; PHP CS Fixer sem desvios.
  Testes novos: `McpApprovalPageTest`, `GoogleOAuthTest`, `HealthTest` e casos do PDF em `McpHttpEndpointsTest`.
  O caminho de sucesso do callback Google e do PDF com token real não tem teste: depende do Google ou de um token
  OAuth emitido, e o original também não testa esses caminhos.
- **Próximo passo:** revisão e merge dos PRs #25 e #27; depois a Etapa 11 (troca na VPS). O healthcheck já responde
  em `/health.php`.
- **Pendente:** `email-asset.php` fica com quem fizer as telas de e-mail.


### 2026-11-23 00:21: Codex (branch `codex/etapa-10-email-smtp-transport`)

- **Ponto de parada:** PR #31 integrado após os quatro checks. Na worktree da branch do SMTP, o compositor
  MIME e seus testes estão locais, ainda sem commit de código. Dois testes unitários passaram, 10 asserções.
- **Próximo passo:** montar a sessão SMTP e a integração com egress em ambiente isolado. O worker externo
  fornece confirmação de aceite; falha sem código inequívoco ou timeout após entrega deve permanecer incerto.
  Não há conexão, envio, agendamento ou deploy neste ponto.

### 2026-11-23 00:17: Codex (branch `codex/etapa-10-email-delivery-step`)

- **Feito:** passo de execução une reserva, leitura segura e finalização por transporte injetável. Sem
  transporte pronto, não consome tentativas; resultado incerto não reabre a tarefa. O contrato não tem
  implementação real nem está ligado a rotas, comandos ou agendamento.
- **Validado:** VPS isolada com PostgreSQL 17.11, 61 testes de e-mail, 374 testes completos, 3.227 asserções
  e cobertura PCOV de 71,01%; Larastan, PSR-12 e migrations aprovados. Somente transporte simulado.
- **Próximo passo:** adaptador SMTP testado com servidor isolado, com classificação conservadora das
  respostas e sem iniciar envios automáticos. Sem deploy ou alteração operacional neste recorte.

### 2026-11-23 00:09: Codex (branch `codex/etapa-10-email-job-payload`)

- **Feito:** o conteúdo cifrado só é aberto para a tarefa em processamento com seu token ativo. Dados
  inválidos ou cujo destinatário diverge dos metadados são recusados sem pôr conteúdo na exceção.
- **Validado:** 53 testes de e-mail; na VPS isolada, 366 testes, 3.148 asserções e 70,93% de cobertura.
  Larastan, PSR-12 e migrations passaram. VPS testada antes do merge do PR #29; o CI valida a base combinada.
- **Próximo passo:** ligar essas peças com transporte substituível e testar o processamento com transporte falso,
  sem habilitar consumo operacional ou envio real.

### 2026-11-23 00:03: Codex (branch `codex/etapa-10-email-job-outcome`)

- **Feito:** registrar aceite ou não entrega comprovada exige o token ativo. Retentativas seguem os intervalos
  da referência (60 s a 1 h), sem reaproveitar token ou reabrir entregas incertas. Conteúdo sensível cifrado
  é descartado após resultado definitivo; payload não sensível e metadados continuam no histórico.
- **Validado:** 54 testes na área de e-mail e 367 na suíte isolada da VPS (3.150 asserções, 70,94% de cobertura).
  PostgreSQL 17.11, migrations, Larastan e PSR-12 passaram. Nenhum envio, deploy ou acesso ao banco operacional.
- **Próximo passo:** abertura do conteúdo cifrado estritamente vinculada à reserva ativa; sem transporte nesta etapa.

### 2026-11-22 23:58: Claude Code (branch `claude/admiring-galileo-gxz1s2`)

- **Feito (Etapa 8, telas), na mesma branch do PR #27:**
  - `f6fc7c9` central de Automações (`AutomationsController`, `automations/index.blade.php`) e editor visual
    (`AutomationController`, `automations/show.blade.php` + parciais de `includes/automation/`). As opções dos campos do
    editor ficam em `App\Domain\Automations\AutomationEditorOptions`; os dados dos cartões da lista são preparados no
    controller (o original decodificava o workflow dentro da view).
  - `4f62f3f` chamadas do editor em `/api/automation-*.php` (mesmos caminhos do original, porque o JS do editor os chama
    direto), dentro do grupo com login. Detalhe da execução em `Execution\AutomationExecutionDetail`.
  - `a9f1cf8` webhook público `/api/automation-webhook.php` (em `routes/api.php`, sem sessão); lógica em
    `AutomationWebhookReceiver`.
- **Pendências conhecidas:** o botão "Conectar Google" do editor aponta para `/integrations/google/connect.php` do
  original, que chega com as telas da Etapa 9. Na lista de Automações, o título encosta na barra lateral: o HTML e o CSS
  são os mesmos do original (provável que lá fique igual); não alterei sem pedido.
- **Testado:** 19 testes novos; suíte completa com 506 testes, cobertura 71,79%; Larastan 0 erros; PSR-12 ok. Capturas
  da lista e do editor conferidas (o canvas carrega sem erros no console).
- **Próximo passo:** Etapa 9 (telas e servidor do MCP, OAuth e conexão Google) e Etapa 11 (troca na VPS).

### 2026-11-22 23:54: Codex (branch `codex/etapa-10-email-job-state`)

- **Feito:** a reserva escolhe apenas tarefas vencidas e elegíveis, incrementa as tentativas e grava um token
  de execução sem ler conteúdo. No PostgreSQL usa `FOR UPDATE SKIP LOCKED`. Diferentemente da referência,
  não recicla uma tarefa em processamento só porque sua trava envelheceu: a entrega pode já ter ocorrido.
- **Validado:** 51 testes de e-mail, incluindo duas conexões concorrentes no PostgreSQL 17.11 descartável.
  Suíte completa na VPS isolada: 364 testes, 3.119 asserções e cobertura 70,88%; Larastan, PSR-12 e migrations passaram.
- **Próximo passo:** registrar o resultado somente para o token ativo e limitar retentativas a falhas comprovadas.
  Nenhum transporte, envio real, deploy ou acesso ao banco operacional.

### 2026-11-22 16:20: Claude Code (branch `claude/admiring-galileo-gxz1s2`)

- **Feito:** `56b8226` callbacks assinados do conector, que faltavam desde a Etapa 5, em `routes/api.php` com os
  caminhos `.php` do original (`/api/whatsapp-broadcast-status.php`, `/api/whatsapp-community-member-event.php`,
  `/api/whatsapp-poll-response.php`, `/api/whatsapp-engagement-event.php`, `/api/mcp-schedule-dispatch-guard.php`), os
  mesmos do `whatsapp-connector/.env.example`. HMAC e tamanho máximo do corpo no middleware
  `VerifyConnectorSignature` (parâmetro = maior tamanho recusado); eventos de membros/conexão/lista de bloqueio/mensagem
  em `App\Domain\WhatsApp\Callbacks\ConnectorEventReceiver`; liberação de trabalhos em `ConnectorDispatchGuard`.
- **Diferença do original:** no evento `connection_connected`, as duas gravações (status/telefone e primeira conexão)
  ficam numa transação.
- **Testado:** 9 testes novos; suíte completa com 487 testes, cobertura 71,34%; Larastan 0 erros; PSR-12 ok.
- **Onde parou:** Etapa 7 (telas) e os callbacks da Etapa 5 completos na branch. Falta abrir o PR desta branch (junto ou
  depois do PR do domínio do MCP, `claude/etapa-9-mcp-dominio`, que está mesclado nela). Próximas etapas: telas de
  Automações (8), telas e servidor do MCP/OAuth (9) e troca na VPS (11).

### 2026-11-22 16:12: Claude Code (branch `claude/admiring-galileo-gxz1s2`)

- **Feito:** telas da Etapa 7 completas na branch (ainda fora da `main`):
  - `bea2636` disparos, enquetes e agendamentos (`BroadcastActions`, `PollActions`, `ScheduleActions`; a entrega comum ao
    conector fica em `BroadcastDispatcher`);
  - `e0b6a7e` contatos e grupo de entrada (`ContactActions`, `GroupActions`);
  - `56c48c2` Comunidades (`CommunityActions`, 10 ações). As 29 ações do mapa `$campaignActionFiles` do original estão
    em `CampaignController::ACTION_HANDLERS` (conferido por diff);
  - `f8dc77a` link público (`/join?c=token` e `/{slug}`, sem sessão nem CSRF, slug registrado por último em
    `routes/web.php`); lógica em `App\Domain\Campaigns\Join\CampaignJoinResolver`.
- **Mudança de comportamento (registrada no commit):** a mensagem de sessão `error` passa a aparecer na tela da campanha.
  No original ela não era exibida ali (só na próxima página com toasts).
- **Lacuna encontrada fora da minha área:** os callbacks assinados do conector **não existem** no Laravel, embora a
  Etapa 5 conste como concluída. Faltam `whatsapp-broadcast-status.php`, `whatsapp-community-member-event.php` (métricas
  de membros, captura de contatos, lista de bloqueio, status de conexão, eventos de automação),
  `whatsapp-poll-response.php`, `whatsapp-engagement-event.php` e `mcp-schedule-dispatch-guard.php`, todos em
  `public/api/` do original; o `whatsapp-connector/.env.example` daqui ainda aponta para esses caminhos `.php`. Sem eles,
  disparos ficam sem confirmação e as métricas/contatos/automações não recebem eventos. Próximo passo sugerido: portar
  em `routes/api.php` mantendo os caminhos `.php` (como já foi feito com `/api/worker/*.php`).
- **Observação de teste:** `CampaignLinkBurstTest` deixa chaves no Redis com TTL de ~4 min; rodá-lo de novo antes disso
  falha. No CI (Redis novo, uma execução) passa. Não mexi no teste.
- **Testado:** suíte completa com 478 testes e cobertura 71,18% (Redis local esvaziado antes); Larastan 0 erros; PSR-12 ok.

### 2026-11-22 02:18: Claude Code (branch `claude/admiring-galileo-gxz1s2`)

- **Feito:** `cb83e05` POST da tela da campanha (`POST /campaign`, rota `campaigns.act`, mesma URL do GET). Cada grupo de
  `includes/campaign/actions/*.php` vira uma classe em `app/Domain/Campaigns/Panel/` que implementa
  `CampaignPanelAction` e devolve `CampaignActionResult` (mensagens de sessão e query de volta) ou lança `LogicException`
  com a mensagem para o usuário. O mapa ação → classe fica em `CampaignController::ACTION_HANDLERS`.
  Portados: `LinkActions`, `NumberActions` (inclui o JSON de `add_campaign_whatsapp_account`), `ModelDraftActions`,
  `WelcomeActions`. Apoio: `CampaignPanelInput` (campos, arquivos e `operationId()`), `CampaignPanelMedia` (os
  `stageCampaign*` do original), `CampaignPanelConnections` (`connectedCampaignConnection` e
  `synchronizeCampaignSenderStatuses`), `ManagedMedia::stageUploadedVoiceNote`.
- **Decisão:** o original derivava IDs de operação de `hash(usuário|campanha|ação|csrf_token)` com token rotativo por
  formulário. No Laravel o token é fixo na sessão; `CampaignPanelInput::operationId()` usa um nonce de sessão
  (`campaign_operation_nonce`) que o controller troca depois de cada ação concluída. Mesmo efeito: envio duplicado da
  mesma página repete o ID, nova ação recebe outro.
- **Onde parou / próximo passo:** faltam as classes de `broadcasts.php` (create/execute/delete de disparo e rascunho),
  `polls.php`, `schedules.php`, `contacts.php`, `groups.php` e `communities.php` (11 ações, a maior). Para cada uma:
  criar a classe em `Panel/`, registrar as ações em `ACTION_HANDLERS` e trazer testes. Os helpers que faltam no
  domínio (`cancelScheduledEntryForReplacement`, `campaignProvisioningFailureMessage`, `communitySettingsForCampaign`,
  `provisionCampaignSecondariesForTarget`) estão em `includes/campaign/helpers.php` do original. Depois: `join.php`.
- **Testado:** suítes `tests/Feature/Campaigns` e `tests/Feature/Groups` com 82 testes passando; Larastan 0 erros; PSR-12
  ok. A suíte completa rodou por último antes da tela da campanha (437 testes, cobertura 70,72%); rodar de novo com
  cobertura antes de abrir o PR. Correção da entrada anterior: lá saiu "446 testes", o número certo era 437.
- **Commits desta sessão:** `5463624`, `1b7afc5`, `ec2c333`, `cb83e05` (e os do quadro).

### 2026-11-22 02:12: Claude Code (branch `claude/admiring-galileo-gxz1s2`)

- **Base:** a branch mescla `claude/etapa-9-mcp-dominio` (domínio do MCP, ainda fora da `main`), porque a tela de
  campanhas depende dele. Integrar o PR do MCP antes ou junto com esta branch.
- **Feito (Etapa 7, telas):**
  - `5463624` lista de Campanhas (`CampaignsController`, `campaigns/index.blade.php`): filtros, paginação, criar, editar
    e excluir, imagem privada. O ramo "plano Free" do original some (no self-host `Plan::current` é sempre self_hosted).
  - `1b7afc5` APIs, mídias e exportações da tela da campanha (`CampaignDataController`, `CampaignBroadcastController`,
    `CampaignEngagementController`, `CampaignTargetsController`, `CampaignMediaController`, `CampaignPollExportController`),
    todas em `/campaigns/...` com nomes `campaigns.*`. `OperationProgress` e `AdminExport` (→ `App\Domain\Exports\SpreadsheetExport`)
    portados. **Mudança transversal:** `App\Http\Middleware\PreventRequestForgery` substitui o CSRF do Laravel no grupo
    `web` e aceita também o campo `csrf_token`, que os JS copiados do original enviam (formulário e JSON).
  - `ec2c333` tela da campanha (`CampaignController@show`, `campaigns/show.blade.php` + 17 parciais em
    `campaigns/partials/`), dados em `App\Domain\Campaigns\CampaignPage` (porte de `includes/campaign/data.php`).
    As parciais foram convertidas do PHP original para Blade por script e revisadas; o markup é o mesmo.
- **Onde parou:** falta o POST da tela da campanha (rota `POST /campaign`, mesma URL do GET, porque os formulários do
  original não têm `action`). São as 29 ações de `includes/campaign/actions/*.php` (números, link, enquetes, disparos,
  rascunhos, agendamentos, contatos, boas-vindas, Comunidades, grupos) e o JSON de `add_campaign_whatsapp_account`.
  Em erro, redirecionar de volta com `withErrors(['action' => ...])` e `withInput($request->only('action'))`: as
  parciais usam `old('action')` para reabrir o diálogo certo. Mensagens de sessão usadas pelas parciais: `success`,
  `pending`, `operation_progress` (JSON), `contact_sync_result` (JSON), `contact_manager_return`.
  Depois: `join.php` (página pública do link inteligente) e as telas de Automações e MCP.
- **Testado:** 446 testes, Larastan 0 erros, PSR-12 ok, cobertura 70,72% (antes da tela da campanha). Ambiente local:
  PHP 8.4 compilado em `/opt/php84`, PostgreSQL 16 e Redis locais. Capturas da lista e da tela da campanha conferidas.
- **Dica de ambiente (nuvem):** o proxy bloqueia os zips do GitHub; `composer install --prefer-source` funciona, menos
  `phpstan/phpstan` (só tem dist): clonar o repositório dele e apontar o `dist.url` para o zip local num lock temporário.

### 2026-11-19 01:16: Claude Code (branch `claude/etapa-9-mcp-dominio`)

- **Feito:** domínio do MCP portado em `app/Domain/Mcp/` (61 classes: ferramentas de leitura e escrita, aprovações,
  execução aprovada, idempotência, conteúdo, agendamentos, OAuth). Os arquivos do original com várias classes
  (entidades e repositórios OAuth) foram separados, uma classe por arquivo.
- **Pacotes novos:** `mcp/sdk`, `league/oauth2-server`, `nyholm/psr7`, `nyholm/psr7-server`.
- **Correção importante em todos os domínios portados:** o código antigo abria transações direto no PDO; quando chamava
  um repositório no estilo Laravel (ex.: `ContactRepository` dentro das ferramentas do MCP), o `DB::transaction()`
  tentava abrir outra transação e quebrava. Agora usa `LegacyDb::begin/commit/rollBack`, que passam pelo contador do
  Laravel (a transação interna vira savepoint). **Quem portar código novo do original deve usar esses três métodos.**
- **Outras mudanças:** `ManagedMedia::stageVoiceNoteBytes` (mensagem de voz com ffmpeg); `McpProtocolSessionStore` usa o
  Redis do Laravel; o CI instala ffmpeg; `TruncatesDatabase` coloca as sequences em 100000 (os testes portados usam IDs
  fixos sem avançar a sequence).
- **Testes:** 38 smoke tests do MCP convertidos e 4 testes novos (leituras, escopos, contexto do token/cancelamentos,
  configuração de Comunidades) e mais um do motor de automações. Cobertura do CI: 70,31%.
- **Ficaram de fora (20 testes do MCP do original):** os de concorrência no PostgreSQL isolado e os que montavam
  esquemas SQLite próprios ou dependiam de fixtures HTTP. A lista está nos nomes `mcp_postgres_*`, `mcp_oauth*`,
  `mcp_schedule_edit*`, `mcp_schedule_route*`, `mcp_community_permissions`, `mcp_http_read_tools` etc. do original.
- **Próximo passo:** telas de Campanhas (`campaigns.php`, `campaign.php`, APIs `campaign-*`/`community-*`, `join.php`),
  depois Automações e MCP (servidor `/mcp`, OAuth, consentimento e configurações).


### 2026-11-19 00:35: Codex (branch `codex/etapa-10-email-template-queue`)

- **Feito:** `EmailTemplateQueue` valida o destinatário, bloqueia leitura concorrente de edição do modelo
  durante a inserção e grava a mensagem cifrada na fila existente. O assunto com código de acesso não vai para
  metadados de mensagens sensíveis. O destinatário normalizado prevalece sobre a variável de e-mail do chamador.
- **Validado:** 49 testes de e-mail (3 novos); VPS isolada com 362 testes, 3.098 asserções e cobertura PCOV 70,84%.
  Larastan, PSR-12 e migrations passaram. Transporte não acionado; sem deploy ou acesso ao banco operacional.
- **Próximo passo:** reserva concorrente de tarefas e transições de execução, ainda sem iniciar transporte SMTP.

### 2026-11-18 22:20: Codex (branch `codex/etapa-10-email-template-queue`)

- **Início:** renderização do PR #24 integrada após CI verde. Conferidos `EmailService::queueTemplate`,
  `EmailDeliveryRepository::enqueue` da referência e a tabela `email_logs` no Laravel. Reutilizar a tabela
  e a criptografia de dados existente; não incluir corpo, HTML ou códigos de recuperação nos logs.
- **Próximo passo:** implementar o enfileiramento explícito com destinatário válido e modelo habilitado,
  persistência cifrada e testes isolados. Não publicar código de envio nem mexer no sistema operacional da VPS.

### 2026-11-18 22:16: Codex (branch `codex/etapa-10-email-template-render`)

- **Feito:** renderizador de modelo salvo compõe assunto, texto e HTML. O modo texto mantém layout, chamada para ação
  e rodapé da referência, usando a marca já versionada e a URL da instalação, sem o asset privado histórico.
  O modo HTML retorna fragmento limpo, com variáveis escapadas para não virarem marcação e URLs conferidas após interpolação.
  Não preenche dados do destinatário com exemplos nem conecta o transporte.
- **Validado:** 46 testes de e-mail, 5 novos; suíte isolada na VPS com 359 testes, 3.068 asserções e cobertura PCOV 70,78%.
  Larastan, PSR-12, migrations e prévia Chrome/Playwright a 900 e 390 px passaram. O runner PHP precisou de mais
  memória para executar a suíte completa com PCOV; sem mudança no ambiente operacional.
- **Próximo passo:** enfileirar mensagens sem ligar SMTP; não alterar autenticação ou enviar e-mails reais.

### 2026-11-18 21:57: Codex (branch `codex/etapa-10-email-template-render`)

- **Início:** catálogo do PR #22 integrado após CI verde com o domínio de Automações na base.
  O próximo recorte reaproveita `EmailTemplateContent`, `EmailTemplateReader` e a composição do
  `EmailTemplateService::renderTemplate` da referência. Conferido que o layout original busca um asset
  histórico via `email-asset.php`; não introduzir dependência da instalação antiga nem URL externa fixa.
- **Critérios:** resultado determinístico para assunto/texto/HTML, identidade do original, variáveis e links
  validados, sem transporte ou mudanças no fluxo real de autenticação. Nenhum código novo de renderização foi publicado.

### 2026-11-18 21:54: Codex (branch `codex/etapa-10-email-template-catalog`)

- **Feito:** catálogo com 15 modelos padrão de conta, equipe e relatórios em pt-BR, en-US e es-ES, sem modelos
  comerciais. `grupizo:provision-email-templates` usa o idioma da instalação ou `--locale` e só insere chaves ausentes.
  Replicação do comando não modifica personalizações, status ou histórico. Sem disparo de e-mail ou seed automático.
- **Validado:** 41 testes de e-mail (4 novos); na VPS isolada, 343 testes totais, 2.968 asserções e cobertura
  PCOV de 74,18%. PHP 8.4.27, PostgreSQL 17.11 e Redis 7.4.12. Estilo, Larastan e ciclo de migrations também passaram.
- **Próximo passo:** renderização do documento de e-mail com paridade do original, sem ligar o transporte.
  A suíte da VPS foi rodada antes da integração do domínio de Automações na main; o CI do PR valida a base atual.

### 2026-11-18 21:47: Codex (branch `codex/etapa-10-email-template-catalog`)

- **Início:** PR #21 integrado com CI verde. Na referência, `EmailTemplateRepository::definitions` reúne modelos
  por área e `syncDefaults` só insere as chaves ausentes. A porta deve preservar assunto, texto, variáveis e
  sinalização de modelo obrigatório para conta, equipe e relatórios; não portar billing, trial, reembolso,
  faturamento fiscal ou suporte comercial.
- **Próximo passo:** adicionar provisionamento explícito, separado das leituras, com teste de repetição sem
  sobrescrever conteúdo ou alterar revisões. Nenhum código do catálogo foi publicado.

### 2026-11-18 21:43: Codex (branch `codex/etapa-10-email-template-write`)

- **Feito:** `EmailTemplateWriter` permite editar, restaurar o padrão e restaurar uma revisão do mesmo modelo.
  Confere administrador da instalação, reaproveita idempotência e trava o modelo durante a transação. Validação,
  revisão anterior, gravação e auditoria sem conteúdo são atômicas; modelos obrigatórios continuam habilitados.
- **Validado:** VPS com PHP 8.4.27, PostgreSQL 17.11 e Redis 7.4.12 isolados: 37 testes de e-mail (4 novos),
  339 testes na suíte completa, 2.819 asserções e cobertura 74,12%. Larastan, PSR-12 e ciclo de migrations aprovados.
- **Próximo passo:** catálogo inicial dos modelos pertinentes ao self-host, sem sobrescrever personalizações nem
  reintroduzir modelos comerciais do SaaS. Sem deploy, envio de e-mail ou acesso ao banco operacional.

### 2026-11-18 21:37: Codex (branch `codex/etapa-10-email-template-write`)

- **Início:** conferido `EmailTemplateRepository::saveContent`, `restoreDefault` e `restoreRevision` na referência.
  A instalação Laravel já tem `InstallationAdministration`, `installation_configuration_writes` para idempotência
  e `AuditLogger::recordStrict`; reaproveitar esses contratos e as tabelas atuais, sem reintroduzir o backoffice SaaS.
- **Critérios da próxima entrega:** impedir escrita por não administradores e replay da mesma chave; manter modelos
  obrigatórios habilitados; salvar revisão anterior e auditoria na mesma transação; restringir restauração ao modelo
  da revisão e passar novamente pelo validador do PR #19. Não expor o conteúdo do e-mail na auditoria.
- **Ponto de partida:** PRs #18, #19 e #20 integrados; nenhuma alteração de código da escrita neste ponto.

### 2026-11-18 21:34: Codex (branch `codex/etapa-10-email-template-read`)

- **Feito:** `EmailTemplateReader` implementa consulta por chave, lista ordenada com filtros e histórico de revisões
  por modelo. A relação de autoria usa `users`, porque o self-host não tem `admin_users`. Leituras não executam seed
  como efeito colateral: o provisionamento de modelos padrão fica separado.
- **Validado:** 33 testes da área de e-mail, incluindo 3 novos testes de integração; na suíte completa da VPS,
  335 testes, 2.791 asserções, cobertura 74,01% e nenhuma falha. PHP 8.4.27, PostgreSQL 17.11 e Redis 7.4.12.
  Larastan, PSR-12 e ciclo de migrations passaram. Nenhum deploy ou envio de e-mail.
- **Próximo passo:** gravar e restaurar versões dos modelos com autorização, transação e auditoria; não ligar envio
  nem interface antes dos testes correspondentes.

### 2026-11-18 21:27: Codex (branch `codex/etapa-10-email-template-rules`)

- **Feito:** `EmailTemplateRepository::validateContent` e interpolação de `EmailTemplateService` do original →
  `App\Domain\Email\EmailTemplateContent`. São preservadas a normalização, a lista de variáveis por modelo,
  a remoção de quebras no assunto e a limpeza do HTML antes e depois da interpolação. Erros estão nos três idiomas.
- **Validado:** 13 testes novos, 30 na área de e-mail e 332 na suíte completa da VPS (2.776 asserções,
  cobertura PCOV 73,94%, PHP 8.4.27, PostgreSQL 17.11 e Redis 7.4.12 isolados). Larastan, estilo e ciclo de migrations
  aprovados. Sem envio, dependências de produção ou alterações no banco operacional.
- **Próximo passo:** portar o acesso aos modelos persistidos e suas revisões. Renderização de documento,
  persistência de edições, telas e envio continuam em tarefas separadas.

### 2026-11-18 21:17: Codex (branch `codex/etapa-10-email-html`)

- **Entregue para revisão:** filtro de HTML dos modelos de e-mail da Etapa 10 e testes, no mesmo commit desta entrada.
- **Validação na VPS:** fontes locais conferidas por SHA-256; PHP 8.4.27, PostgreSQL 17.11 descartável e Redis 7.4.12
  em rede Docker isolada. Migrations (aplicar, reverter, reaplicar), Larastan nível 6 e PSR-12 aprovados.
  Suíte completa: 319 testes, 2.748 asserções, nenhuma falha, cobertura PCOV de 73,88% (piso de 70%).
  Os 17 testes do filtro também passaram isoladamente. As quatro falhas observadas no Windows não ocorreram no Linux.
- **Próximo passo:** revisão e integração do PR; o porte dos modelos e do envio de e-mail continua separado.
  Sem deploy, sem envio real e sem acesso ao banco operacional.

### 2026-11-18 21:10: Codex (branch `codex/etapa-10-email-html`)

- **Feito:** `app/EmailHtmlSanitizer.php` do projeto de referência → `app/Domain/Email/EmailHtmlSanitizer.php`;
  os 15 casos originais → `tests/Unit/Email/EmailHtmlSanitizerTest.php`, com dois casos adicionais (entrada vazia e
  limite UTF-8). O processamento com DOM foi preservado; sem DOM, a limpeza falha em vez de emitir HTML parcialmente
  filtrado. Não foram portados envio, telas, rotas nem o serviço de interpolação. Ao portar o serviço, manter a
  sanitização antes e depois da interpolação, como no original.
- **Testado:** 17 testes do filtro (19 asserções), 90,91% de cobertura do filtro, Larastan nível 6 e PHP CS Fixer
  aprovados. Suíte geral em PostgreSQL 17.11 temporário: 319 testes, 4 falhas fora do porte, 2 pulados e 73,27% de
  cobertura (piso 70%). Falhas locais: transliteração e timeout em PDF, status no painel de Workers e janela de
  bloqueio no login. Nenhuma dessas áreas foi alterada.
- **Onde parou:** código sem commit no worktree local `D:/codigo/grupizo-laravel-codex-email`. A reserva
  inicial é o commit `ac14e95`. Próximo passo: repetir a validação em ambiente equivalente ao CI; só então
  commitar o código e abrir PR. Sem deploy, sem e-mails reais e sem mudança no projeto de referência.

### 2026-11-18 21:10: Claude Code (branch `claude/etapa-8-dominio`)

- **Feito:** domínio de Automações portado em `app/Domain/Automations/` (todos os `app/Automation*.php` e `app/Automation/`
  do original), com o mesmo desenho do porte de campanhas. Definições de nós (`Nodes/`), `WorkflowItem` e
  `ExecutionContext` continuam estáticos.
- **Infraestrutura compartilhada (renomeada):** `App\Support\LegacyDb` (era `Campaigns\Support\CampaignDb`) e o novo
  `App\Support\LegacyConfig` (o `Config` do original), que lê de `config('grupizo.legacy_env')`. Essa chave tem as
  59 variáveis do `.env` que automações e MCP usam (`MCP_*`, `GOOGLE_*`, `REDIS_URL`).
- **Testes:** 7 smoke tests do original convertidos e `AutomationRepositoryFlowTest`; cobertura do CI em 70,35% (margem
  pequena: quem portar código grande precisa trazer testes junto).
- **Ordem que descobri:** o MCP (Etapa 9) depende das automações e do domínio de campanhas, e a tela de campanhas depende
  do MCP (`McpCampaignNumberAdditionTools`). Próximo passo: domínio do MCP, depois as telas de campanhas, automações e MCP.
- **Onde parou:** PR #17 com CI verde, aguardando a pessoa aprovar a integração.

### 2026-11-18 20:35: Claude Code (branch `claude/etapa-7-dominio`)

- **Feito:** domínio de Campanhas portado em `app/Domain/Campaigns/` (todos os `app/Campaign*.php` e
  `WelcomeConfigurationGate.php` do original, cerca de 9 mil linhas):
  - repositórios e utilitários estáticos viraram classes de instância (chamadas entre eles via `app(Classe::class)`);
  - os fluxos montados com closures (`CampaignCommunityCreationWorkflow`, `CampaignModelWorkflow`,
    `CampaignWelcomeService` etc.) mantêm o desenho original, com fábricas `production()`;
  - `Support\CampaignDb`: o `Database` do original (PDO direto, linhas associativas) sobre a conexão do Laravel;
  - `Support\McpCampaignGate`: as leituras do MCP que as campanhas fazem. **A Etapa 9 pode trocar** por sua própria
    implementação (`requireClient`, `hasBlockingScheduleIntent`);
  - `WelcomeConfigurationGate` implementa `WelcomeConfigurationGateInterface` (binding no `AppServiceProvider`).
- **Achado no original:** várias consultas `UPDATE ... INNER JOIN` (sintaxe MySQL) eram preparadas e logo
  substituídas pela versão portável; eram código morto, removido aqui.
- **Testes:**
  - `tests/Support/TruncatesDatabase`: o domínio abre transações próprias, então esses testes não usam
    `RefreshDatabase`. As tabelas são esvaziadas antes e depois, e as linhas padrão de `egress_settings` e
    `email_settings` são recolocadas (o `TRUNCATE ... CASCADE` do PostgreSQL apaga `email_settings`).
  - `tests/Support/CampaignFixtures`: workspace de campanhas, organizações para donos inseridos com IDs fixos e gatilhos
    de falha no PostgreSQL.
  - 14 testes smoke do original convertidos (excluídos do Larastan por falsos positivos com closures por referência)
    e 2 testes novos. Cobertura do CI: 73,81% (o domínio de campanhas está em ~52%).
- **Incidente corrigido:** o commit `aa1c1e4` levou por engano 174 arquivos do repositório antigo (`app/*.php`) para a
  branch; foi revertido em `03c02ee` (árvore idêntica ao commit anterior).
- **Dica para quem rodar testes:** o `phpunit.xml` usa SQLite em memória; o CI usa PostgreSQL. O domínio de
  campanhas só funciona de verdade no PostgreSQL.
- **Próximo passo:** telas de Campanhas (`campaigns.php`, `campaign.php`, APIs `campaign-*` e `community-*`,
  `join.php`, `open-whatsapp-invite.php`, exportações e mídias).

### 2026-11-18 19:55: Claude Code (branch `claude/etapa-10-telas`)

- **Feito:** `9cb17c1` porta as telas de Relatórios (`reports.php`, `report.php`, `report-pdf.php`, `report-print.php`) em
  `ReportsController`:
  - `GET/POST /reports` (`reports.index`/`reports.store`): biblioteca do cliente ativo e geração; sem cliente ativo vai
    ao painel, como no original;
  - `GET /reports/view?report=` (`reports.show`), `GET /reports/pdf?report=` (`reports.pdf`);
  - `GET /reports/print` (`reports.print`), **fora do grupo auth**: o WeasyPrint abre com a assinatura curta do
    `ReportPdfService::signedRenderUrl`.
- **Domínio:** `ReportRepository::campaignsForClientOwned()` (campanhas não excluídas do cliente, mais novas primeiro).
  Quando a etapa 7 portar o `CampaignRepository`, dá para trocar por ele.
- **Mudança em teste do Gemini:** `tests/Unit/Reports/ReportRendererAndPdfServiceTest.php` registrava uma rota falsa
  `reports.print`; agora confere a rota real.
- **Testado:** 10 testes Feature (`tests/Feature/Reports/ReportsScreenTest.php`): geração completa, título padrão,
  validações na ordem do original, relatórios alheios ou não concluídos, página assinada. O download em PDF real não
  é testado aqui (precisa de Python/WeasyPrint; o teste do Gemini cobre o serviço no CI). Suíte completa: erram só os 2
  de PDF que precisam de Python; Larastan e CS Fixer limpos.
- **Pendências:** links "Relatório" a partir das campanhas (`?campaign=`) virão com a etapa 7.

### 2026-11-18 19:05: Claude Code (branch `claude/etapa-5-worker-api`)

- **Feito:** `810df88` porta `public/api/worker/*.php` em `ExternalWorkerController`, nos **mesmos caminhos**
  (`/api/worker/pair.php`, `heartbeat.php`, `claim.php`, `result.php`, `tunnel-auth.php`, `tunnel-policy.php`), porque o
  `grupizo-worker.py` instalado e o conector (`whatsapp-connector/src/infrastructure/worker-tunnel.mjs`) usam esses
  endereços.
- **Novo arquivo de rotas:** `routes/api.php`, registrado em `bootstrap/app.php` (`api:`). O grupo `api` do Laravel não
  tem sessão, cookies nem CSRF. Quem precisar de outras rotas chamadas por máquinas (webhooks, callbacks do conector)
  pode usar esse arquivo.
- **Config nova:** `grupizo.workers.claim_wait_seconds` (`GRUPIZO_WORKER_CLAIM_WAIT_SECONDS`, padrão 20): espera do long
  poll do `claim.php`. Os testes usam 0.
- **Testado:** 10 testes Feature (`tests/Feature/Workers/ExternalWorkerApiTest.php`): pareamento único, limite de
  tentativas, JSON inválido, token ausente ou revogado, métricas, fila (claim → result com lease certo e errado) e
  assinatura HMAC das rotas internas. Suíte completa: erram só os 2 de PDF que precisam de Python; Larastan e CS Fixer
  limpos.
- **Etapa 5 completa** com este PR (Números, Contas, Workers e APIs do worker).
- **Pendências:** nenhuma desta tarefa.

### 2026-11-18 18:37: Claude Code (branch `claude/etapa-5-workers`)

- **Feito:** `0497ad5` porta a tela de Workers do original (`public/settings-workers.php` e `api/workers-status.php`), com
  a mesma marcação, classes e textos, só para administradores da instalação (middleware `grupizo.admin`):
  - `GET/POST /settings/workers` (`WorkersSettingsController`, um POST com campo `action`): `create` (código de
    pareamento; o comando de instalação aparece uma vez, via flash `worker_pairing`, e só se `APP_URL` for HTTPS sem
    caminho), `revoke`, `assign_whatsapp` (conector `POST /worker-tunnels/assignments`) e `fallback`;
  - `GET /settings/workers/status` (rota `settings.workers.status`): JSON da atualização automática do
    `settings-workers.js`, lido de `data-workers-status-url`.
- **Mudanças fora da minha área:**
  - `resources/views/components/layouts/dashboard.blade.php`: nova prop opcional `body-attributes` (lista de atributos
    do `<body>`). O botão copiar do `settings-mcp.js` lê `data-mcp-copy-success`/`-error` do `<body>`, como no original.
    As outras views não mudam.
  - `resources/views/components/settings-nav.blade.php`: a aba Workers aponta para `settings.workers` (era `#`).
  - `app/Support/HumanBytes.php`: substitui o `workerBytes()` do original.
- **Testado:** 14 testes Feature (`tests/Feature/Settings/WorkersSettingsScreenTest.php`) e 1 unitário
  (`tests/Unit/Support/HumanBytesTest.php`); suíte completa: erram só os 2 de PDF que precisam de Python; Larastan e
  CS Fixer limpos.
- **Pendência importante (próxima tarefa):** as APIs que o worker chama ainda **não** existem aqui:
  `/api/worker/pair.php`, `heartbeat.php`, `claim.php`, `result.php`, `tunnel-auth.php` e `tunnel-policy.php`
  (no original, em `public/api/worker/`). O `public/worker/install.sh` e o `grupizo-worker.py` já foram copiados e
  usam esses caminhos. O domínio (`ExternalWorkerRepository::pair/authenticate/storeMetrics`, `EgressGateway::claim/
  complete`, `ExternalWorkerApi`) já está pronto. Sem elas, a tela gera o código, mas o worker não consegue parear.
- **Onde parou / próximo passo:** PR para a `main` aberto, aguardando a pessoa aprovar.

### 2026-11-18 17:33: Claude Code (branch `claude/etapa-5-contas`)

- **Feito:** `d41e99d` porta a central de contas do original (`public/accounts.php`), com a mesma marcação, classes,
  diálogos e textos:
  - `GET/POST /accounts` (`AccountsController` + `AccountActionRequest`, um POST com campo `action`): cartões dos
    clientes com os números; ações `create_client`, `delete_client`, `register_number` e `connect_whatsapp`;
  - excluir cliente encerra antes as sessões do WhatsApp de cada número; se alguma falhar, nada é apagado;
  - criar cliente seleciona o cliente novo e abre `/numbers`, como no original.
- **Fluxo entre as telas (igual ao original):** com cliente ativo, `/accounts` redireciona para `/numbers`; sem
  cliente ativo, `/numbers` (GET e POST) redireciona para `/accounts`. O link "Contas" da sidebar continua em
  `numbers.index`, que era o comportamento do original (`/numbers.php`).
- **Diferença intencional:** os cartões levam a `/numbers?client=ID`, e agora `NumbersController::index` seleciona esse
  cliente se ele for acessível. No original o `numbers.php` ignorava o `?client=`, e o clique voltava para a central
  quando havia mais de um cliente.
- **Fora do escopo (sem planos no self-host):** o selo "x de 1 no Free" e o botão "Adquirir Plus" do original não
  foram portados; `InstallationPolicy` libera clientes e números.
- **Testado:** 17 testes Feature novos (`tests/Feature/Accounts/AccountsScreenTest.php`) e 3 na tela de Números (2 novos,
  1 ajustado); suíte completa: erram só os 2 de PDF que precisam de Python; Larastan e CS Fixer limpos.
- **Dica para testes:** com `POST /connections/statuses` sem resposta, o conector consulta cada número; se o fake
  responder `disconnected` para todos, a sincronização muda o status de todos. Use `status => null` para manter o banco.
- **Onde parou / próximo passo:** PR para a `main` aberto, aguardando a pessoa aprovar. Depois: tela de Workers.
- **Pendências:** nenhuma desta tarefa.

### 2026-11-18 17:15: Claude Code (branch `claude/etapa-5-numeros`)

- **Feito:** `8074174` porta a tela de Números do original (`public/numbers.php`, `api/whatsapp-connection-status.php`
  e `whatsapp-profile-image.php`), com a mesma marcação, classes, diálogos e textos:
  - `GET/POST /numbers` (`NumbersController` + `NumberActionRequest`, um POST com campo `action`): cadastrar, renomear,
    editar, conectar por QR, renovar QR, configurar perfil (nome e foto, também em lote até 50), desconectar e remover;
  - `GET /numbers/connection-status` (`NumberConnectionController::status`), consultado pelo `accounts.js`;
  - `GET /whatsapp/profile-image` (rota `whatsapp.profile-image`), só do próprio usuário.
- **Mudanças fora da minha área:**
  - `public/assets/js/accounts.js` linha 143: o endereço do status vem do atributo `data-connection-status-endpoint`
    da página (fallback `/numbers/connection-status`).
  - `tests/Unit/WhatsApp/WhatsAppProfilePictureCacheTest.php` (teste do Gemini): ele registrava uma rota falsa
    `whatsapp.profile-image`; como a rota real agora existe, o teste passou a conferir a rota real.
  - Sidebar: o link "Contas" leva a `numbers.index` até a lista de Contas (`public/accounts.php`) ser portada.
- **Testado:** 18 testes Feature novos (conector simulado com `Http::fake`); suíte completa com 221 testes, erram só
  os 2 de PDF que precisam de Python; Larastan e CS Fixer limpos; HTML renderizado conferido nó a nó contra a versão
  sem quebra de linhas, e classes e atributos `data-*` batem com o original.
- **Onde parou / próximo passo:** PR para a `main` aberto, aguardando a pessoa aprovar a integração. Depois: lista de
  Contas e tela de Workers da etapa 5.
- **Pendências:** sem cliente ativo, `/numbers` volta ao painel com `accounts.errors.client_missing` (o original
  mandava para `accounts.php`, que ainda não existe aqui).

### 2026-11-18 16:01: Claude Code (branch `claude/views-legiveis`)

- **Feito:** `26d0b4c` quebra as linhas longas das views que escrevi, sem mudar o HTML gerado:
  - Grupos: de 3.143 para 288 caracteres;
  - Contatos: de 2.478 para 268;
  - Lista de Bloqueio: de 900 para 181;
  - `x-whatsapp-preview`: só uma linha quebrada.
- **Como as quebras foram escolhidas:** só onde o navegador não desenha o espaço:
  - entre elementos de bloco;
  - entre filhos de contêineres `flex`/`grid` confirmados no CSS do painel (`public/assets/css`);
  - entre atributos dentro de uma tag;
  - dentro de `<svg>`.

  Nunca entre texto e tag, nunca dentro de `textarea` nem entre a abertura e o fechamento de um elemento vazio.
- **Testado:**
  - O HTML renderizado antes e depois, em 6 situações (com e sem dados, filtros, paginação, mensagens e grupos
    conectados e desconectados), foi comparado nó a nó e saiu idêntico.
  - Uma prova ao contrário confirmou que o comparador acusa um espaço visível inserido de propósito.
  - A suíte PHPUnit segue igual: erram só os 2 testes de PDF que precisam de Python.
- **Para quem for escrever views:** a marcação copiada do original vem em linhas enormes. Vale quebrar desde o início,
  respeitando as mesmas regras: entre botões ou spans fora de contêiner `flex`/`grid`, a quebra vira espaço visível.
- **Pendências:** nenhuma.

### 2026-11-18 15:15: Claude Code (branch `claude/etapa-6-grupos`, Etapa 6 assumida do Gemini)

- **Feito:**
  - **Auditoria do domínio do Gemini** (`app/Domain/Groups/`):
    - O `GroupRepository` tem os mesmos 11 métodos públicos e toca as mesmas tabelas do original.
    - O `GroupOperationGuard`, que não existe no original, reúne com as mesmas consultas as quatro checagens que
      `public/groups.php` fazia antes de editar ou sair:
      - `McpGroupMetadataTools`;
      - `CampaignGroupProvisionWorkflow`;
      - `McpGroupPhotoTools`;
      - `McpCommunityPermissionTools`.
    - Resultado: base fiel, sem mudanças.
  - **Integração:** a branch do Gemini (PR #7) foi mesclada com a `main` atual. O conflito foi só no quadro, e a
    entrada de 04:32 do Gemini foi preservada.
  - **`513fa08` (camada HTTP),** com a mesma marcação, classes, diálogos e textos do original:
    - **`/groups`:** catálogo do cliente ativo, filtros, paginação e sincronização; editar nome, descrição e foto;
      enviar mensagem com imagem; sair do grupo ou da comunidade.
    - **Saída:** o item fica no catálogo como `removed`/`LEFT_BY_USER`, como no original.
    - **Bloqueios:** editar e sair ficam bloqueados enquanto houver edição do MCP ou provisionamento em andamento, e só
      com o número conectado no momento.
    - **`/groups/invite`:** convite em JSON para o botão de renovar ou redirecionamento para o convite, com os mesmos
      códigos de erro de `open-whatsapp-invite.php`.
    - **Componente `x-whatsapp-preview`:** antes `includes/whatsapp-preview.php`, e a Etapa 7 reutiliza nos diálogos
      de campanha.
    - **Registro:** `CommunityPermissionGuardInterface => GroupOperationGuard` no `AppServiceProvider`.
    - **Sidebar:** o link Grupos aponta para a rota nova.
- **Testado:**
  - PHPUnit: 203 testes; erram só os 2 de PDF que precisam de Python, que existe no CI. Os 14 novos de Grupos passam.
  - Larastan nível 6 sem erros e PHP CS Fixer limpo.
  - As classes CSS e os atributos `data-*` conferem com `public/groups.php`, sem nenhum atributo novo ou faltando.
- **Onde parou:** Etapa 6 completa nesta branch, aguardando o CI e a integração. O PR novo inclui os commits do Gemini e
  substitui o PR #7.
- **Pendências para a Etapa 7:**
  - APIs que dependem do `CampaignRepository`: `campaign-available-communities`, `campaign-available-groups`,
    `community-invite` e `community-members`.
  - Workflows de campanha (provisionamento, criação, importação e configuração de comunidades).
  - O link "campanha vinculada" do card de grupo aponta para `#` até existir a rota `campaigns.show`.

### 2026-11-18 15:02: Claude Code (reivindicação da Etapa 6)

- **Feito:** a pedido da pessoa, assumi a Etapa 6 do Gemini. O domínio dele (PR #7, branch
  `gemini/etapa-6-groups-domain`) segue como base, e o trabalho continua na branch `claude/etapa-6-grupos`.
- **Próximo passo:** auditar o domínio portado, integrar com a `main` e entregar as pendências que o Gemini registrou
  (tela `/groups`, APIs `campaign-available-*` e `community-*` e registro do `GroupOperationGuard`).

### 2026-11-18 04:32: Gemini (`etapa-6-groups-domain`, branch `gemini/etapa-6-groups-domain`)

- **Feito (Merge do PR #3 e Camada de Domínio da Etapa 6 — Catálogo e Operações de Grupos e Comunidades):**
  - `e5a6866` (na `main`): a pedido da pessoa, realizado o merge do PR `#3` (domínio da Etapa 4) na `main` com CI 100%
    verde; em seguida `Claude Code (etapa-4-telas)` reivindicou as telas da Etapa 4 e iniciamos o domínio isolado da
    Etapa 6 conforme combinado com a pessoa.
  - `b0207ed`: portados em `App\Domain\Groups\` os serviços de orquestração idempotente sobre os ledgers do conector
    Node da branch congelada `codex/selfhost-phase2-installer`:
    - `CommunityCreationService` (port de `CampaignCommunityCreationService`): criação retomável de comunidade +
      subgrupos sobre o ledger `community-workflows`, com normalização de erros amigáveis traduzíveis para `RATE_LIMIT`
      (`HTTP 429` / `retry_after_ms`) e falhas definitivas vs retomáveis, coberto por
      `tests/Unit/Groups/CommunityCreationServiceTest.php` (`campaign_community_creation_service_smoke.php`).
    - `CommunityImportService` (port de `CampaignCommunityImportService`): importação idempotente de grupos vinculados a
      uma comunidade sobre o ledger `community-imports`, com validação de JIDs `@g.us`, capacidades dos grupos existentes
      e progresso parcial retomável, coberto por `tests/Unit/Groups/CommunityImportServiceTest.php`
      (`campaign_community_import_service_smoke.php`).
  - `98f17c3`: portados `App\Domain\Groups\GroupRepository` e `App\Domain\Groups\GroupOperationGuard`:
    - `GroupRepository`: todos os 11 métodos públicos (`synchronizeAccount`, `paginateForClient`, `filterOptions`,
      `lastSynchronizedAtForClient`, `lastSynchronizedAtForAccount`, `findOwned`, `updateSnapshot`,
      `updatePhotoSnapshot`, `updateInviteSnapshot`, `markUnavailable` e `removeAfterLeave`) com injeção de
      `Illuminate\Database\DatabaseManager`, `connection()->transaction()` compatível com `SAVEPOINT` no PostgreSQL,
      `PDO::FETCH_ASSOC`, tratamento de padding `CHAR(32)` em `whatsapp_accounts.connection_id`, validação estrita de URL
      de avatar (`https://*.whatsapp.net`) e link de convite (`https://chat.whatsapp.com/...`), preservação de snapshot
      quando o conector retorna capacidades parciais e isolamento completo via `effective_client_access`.
    - `GroupOperationGuard`: barreiras de consulta ativa contra corridas com edições MCP de metadados
      (`mcp_group_metadata_edits`), foto (`mcp_group_photo_edits`), permissões de comunidade
      (`mcp_community_permission_edits`) e provisionamento de grupos de campanha
      (`campaign_group_provision_operations`).
    - Testes Feature PostgreSQL em `tests/Feature/Groups/GroupRepositoryTest.php` (portando integralmente
      `group_repository_smoke.php` e `groups_i18n_smoke.php` com as 39 chaves seletivas exigidas por
      `public/assets/js/groups.js`, além de isolamento cruzado entre clientes/membros restritos e rollback com
      `SAVEPOINT`) e `tests/Feature/Groups/GroupOperationGuardTest.php`.
  - `8893bf2`: implementada `App\Domain\WhatsApp\Contracts\CommunityPermissionGuardInterface` em `GroupOperationGuard`
    e validado em teste que `WhatsAppConnector::updateCommunitySettings()` bloqueia alterações quando há operação MCP
    ativa em `mcp_community_permission_edits`.
- **Onde parou:** camada de domínio independente da Etapa 6 (`app/Domain/Groups/`) concluída, sincronizada com
  `origin/main` (`9cebf04`, já com a Etapa 3 integrada) e com PR `#7` aberto em `gemini/etapa-6-groups-domain`.
- **Próximo passo:**
  1. Implementar a camada HTTP/Blade de `/groups` (`GroupController`, `FormRequest`s, view
     `resources/views/groups/index.blade.php` idêntica a `public/groups.php` e endpoints
     `/api/campaign-available-groups`, `/api/campaign-available-communities`, `/api/community-invite` e
     `/api/community-members`, agora desbloqueada por `ManagedMedia` da Etapa 3 e `WhatsAppConnector` da Etapa 5) e
     registrar `CommunityPermissionGuardInterface => GroupOperationGuard` em `AppServiceProvider`.
  2. Portar os workflows de grupo/comunidade acoplados a campanhas (`CampaignGroupProvisionWorkflow`,
     `CampaignCommunityCreationWorkflow`, `CampaignCommunityImportWorkflow`,
     `CampaignCommunityConfigurationWorkflow` e `OperationProgress`) na Etapa 7 junto com `CampaignRepository`,
     `CampaignWhatsAppAccountRepository` e `CampaignWelcomeService`.
- **Testado e resultado:**
  - PHP CS Fixer (`@PSR12`): `0` desvios.
  - Larastan nível 6 (sem baseline): `0` erros.
  - PHPUnit 12.5 contra PostgreSQL + Redis e GitHub Actions CI run `44259329201`: **100% verde**.
- **Commits e branch:** branch `gemini/etapa-6-groups-domain` (`b0207ed`, `98f17c3`, `c881b60`, `8893bf2`, `80cbbf4`).
- **Pendências:**
  - Camada HTTP/rotas/views Blade da Etapa 6 (`/groups` e `/api/{community-*,campaign-available-*}`).
  - Binding `CommunityPermissionGuardInterface => GroupOperationGuard` no `AppServiceProvider`.
  - Workflows de provisionamento e comunidade acoplados a `CampaignRepository` (Etapa 7).

### 2026-11-18 04:26: Claude Code (branch `claude/etapa-4-telas`)

- **Feito:**
  - `4cdb3a6`: cookie de sessão com `Secure` por padrão quando `APP_ENV=production`, como no original. É o achado nº 1
    da auditoria. Tem teste em `tests/Feature/SessionCookieSecurityTest.php`.
  - `d259f90`: telas da Etapa 4 portadas com a mesma marcação, classes, diálogos, textos e JavaScript do original:
    - **Contatos** (`GET/POST /contacts` e `GET /contacts/details`, que devolve JSON sem cache): lista do cliente ativo,
      busca, filtros, paginação, editar nome, importar CSV com tag, tag em lote, excluir em lote, disparo para
      contatos e painel de detalhes.
    - **Lista de Bloqueio** (`GET/POST /blacklist`): restrita ao dono e a quem acessa todos os clientes pelo novo
      middleware `grupizo.full-access` (403 como no original).
    - **Validação:** em `FormRequest`, com as mensagens do original.
    - **JavaScript:** o `contacts.js` mudou numa linha: lê o endereço dos detalhes do atributo
      `data-contact-details-url`, em vez de `/api/contact.php`.
    - **Sidebar:** os links de Contatos e Lista de Bloqueio agora apontam para as rotas novas.
  - `20a4101`: com a Etapa 5 na `main`, o disparo para contatos e a aplicação do bloqueio nos grupos passaram a usar o
    `WhatsAppConnector`, pelas interfaces `ContactBroadcastSender` e `BlacklistEnforcementQueue` (implementações
    `WhatsAppContactBroadcastSender` e `WhatsAppBlacklistEnforcementQueue`, registradas no `AppServiceProvider`).
- **Testado:**
  - PHPUnit: 162 testes OK, 1 pulado (o teste de Redis do Gemini, que roda no CI).
  - Larastan nível 6 sem erros e PHP CS Fixer limpo, no PHP 8.4.
  - Novos: 28 testes Feature, com cada ação, as mensagens de erro, o isolamento entre clientes e entre membros e o
    conector simulado com `Http::fake`.
  - As classes CSS e os atributos `data-*` das duas telas conferem com `public/contacts.php` e `public/blacklist.php`.
- **Onde parou:** telas da Etapa 4 completas, aguardando o CI e a integração do PR na `main`.
- **Pendências:**
  - O bug da busca de contatos continua no sistema em produção (`grupizo/app/ContactRepository.php`, linha 397); aqui
    já está corrigido (`e09e7d1`).
  - A pessoa decidiu não corrigir o sistema antigo por enquanto.

### 2026-11-18 04:40: Gemini (`etapa-10-reports-domain`, branch `gemini/etapa-10-reports-domain`)

- **Feito (Camada de Domínio, Template Compartilhado e Motor PDF da Etapa 10 — Relatórios de Performance):**
  - `994aea7`: portados integralmente a partir da referência congelada (`codex/selfhost-phase2-installer`) os componentes de
    relatórios de performance e geração de PDF sem sobreposição com as tarefas em andamento das Etapas 4 e 6:
    - `App\Domain\Reports\ReportRepository`: criação validada com `ClientService::findAccessible()` e checagem de vínculo da
      campanha ao cliente, normalização das 10 seções (`SECTIONS`), listagens `allForUser()`, `allForClientOwned()` (omitindo
      relatórios consolidados sem campanha no hub comercial, idêntico ao original) e `paginateForCampaignOwned()`, leitura
      isolada por `effective_client_access` em `findOwned()`, leitura restrita a `status = 'completed'` em
      `findForSignedRender()` e transições `markCompleted()` / `markFailed()`.
    - `App\Domain\Reports\ReportService`: resolução e validação de períodos (`today`, `yesterday`, `last_7_days`,
      `last_30_days`, `this_month`, `previous_month` e `custom`, com limite de 731 dias e bloqueio de datas futuras) no fuso
      local da operação (`America/Sao_Paulo` quando `config('app.timezone')` é `UTC`), janelas comparativas UTC vs. período
      anterior de mesma duração e consolidação isolada por `client_id` + `campaign_id` de `summary`, `analysis`, `growth`,
      `communities` (top crescimento, top contatos, ocupação média, vagas disponíveis, alerta `>= 90%` e `hidden_count`),
      `contacts` (novos, existentes e origens), `broadcasts` (confirmados, falhas, sem confirmação e série diária),
      `automations` (em relatórios consolidados do cliente), `health` (score `0..100` e indicadores via `trans_choice()`),
      `incidents` (até 6 ocorrências relevantes) e `insights`.
    - `App\Domain\Reports\ReportRenderer` + `resources/views/reports/partials/report-document.blade.php`: renderização
      compartilhada entre prévia autenticada (`renderDocument`) e impressão/PDF (`renderStandalone` com `csp_nonce`,
      `AssetVersion::stylesheetUrls(['pages/reports.css'])` e `LocaleResolver::toUiLocale()`), gráficos SVG compatíveis com
      CSP e WeasyPrint (`lineChart`, `donut`, `meter`, `bars`, `change`) e paridade 1:1 de DOM, classes CSS e chaves de
      tradução (`pt-BR`, `en-US`, `es-ES`) sem texto visível hardcoded fora da marca `Grupizo`.
    - `App\Domain\Reports\ReportPdfService` + `bin/render-report-pdf.py`: URLs temporárias assinadas por HMAC-SHA256 com
      `AppKeyResolver::appKey()` (`signedRenderUrl` / `verifyRenderToken`, suportando rota nomeada `reports.print` quando
      registrada), geração de PDF temporário em `storage/reports` via `proc_open` (`bypass_shell => true`) com timeout,
      rejeição/limpeza de arquivos `< 1000` bytes, sanitização ASCII em `downloadFilename()` e bloqueio estrito de SSRF e
      path traversal em `LocalAssetsFetcher` (permitindo apenas `data:` e `https://grupizo.invalid/assets/...` dentro de
      `public/assets`).
    - Suíte de testes em `tests/Unit/Reports/ReportRendererAndPdfServiceTest.php` e
      `tests/Feature/Reports/ReportServiceAndRepositoryTest.php` cobrindo todos os contratos de `report_service_smoke.php`,
      `reports_i18n_smoke.php`, validação de tokens assinados, isolamento multi-tenant/cross-campaign e execução real de
      subprocesso Python (`ok`, arquivo truncado/erro em `stderr` e `timeout`).
- **Onde parou:** domínio completo de Relatórios e PDF da Etapa 10 concluído, mesclado com `origin/main` (`9cebf04`, já com
  Etapa 3 integrada e piso de cobertura em `70%`) e pronto para integração.
- **Próximo passo:** telas e endpoints HTTP da Etapa 10 (`/reports`, `/reports/{report}`, `/reports/{report}/pdf`,
  `/reports/print` nomeada `reports.print` e `/mcp/report-pdf` quando o domínio MCP da Etapa 8 estiver disponível), além das
  telas da Etapa 5 (`/whatsapp`, `/settings/workers`, `/api/worker/*` e callbacks do conector).
- **Testado e resultado:**
  - `python3 -m py_compile bin/render-report-pdf.py`: `OK`.
  - PHP CS Fixer (`@PSR12`): `0` desvios em 200 arquivos.
  - Larastan nível 6 (sem baseline): `0` erros.
  - PHPUnit 12.5 contra PostgreSQL 15 + Redis + PCOV (somando `origin/main` + domínio da Etapa 10): **147 testes, 1.836
    asserções (`OK`)**, elevando a cobertura de linhas de `app/` de `87,45%` para **88,66%** (`6455/7281`; mínimo exigido
    pelo CI: `70%`).
- **Commits e branch:** branch `gemini/etapa-10-reports-domain` (`994aea7`).
- **Pendências:**
  - Controllers, `FormRequest`s, rotas (`reports.*`) e views Blade das páginas `/reports` e `/reports/{report}` da Etapa 10
    (dependem também da listagem de campanhas da Etapa 7 no diálogo de geração de relatório) e endpoint `/mcp/report-pdf`
    (dependente dos tokens Bearer MCP da Etapa 8).

### 2026-11-18 04:27: Gemini (`etapa-3-settings-clients`, branch `gemini/etapa-3-settings-clients`)

- **Feito (Etapa 3 completa — Configurações, Mídia Privada, Domínios Customizados, Instalação SMTP e Retenção de Auditoria):**
  - `e21fb9a`: portados `IdentityDocumentValidator` (CPF, CNPJ e telefone), `ManagedMedia` (validação real de MIME via
    `finfo`, limites de dimensões/bytes, nomes aleatórios `48-hex` fora de `public/` e proteção `realpath` contra
    path traversal), `PrivateImageResponder` (`ETag`, `Last-Modified`, `Cache-Control: private`, `Vary: Cookie` e `304`)
    e métodos `profile()`, `updateProfile()`, `company()` e `updateCompany()` em `AccountService` (com criptografia
    `PersonalData` + `documentHash` para CPF/CNPJ e invalidação de `session_version` na troca de e-mail).
  - `1472274`: portados `CustomDomainRepository`, `CustomDomainService` e `CloudflareCustomHostnameProvider` via
    `CustomHostnameProviderInterface` (fluxo de domínio primário + substituto por cliente, migração automática de
    `campaign_smart_links` na ativação e fallback ao remover), `AuditRetentionService` + comando
    `php artisan grupizo:prune-audit-logs` (respeitando `legal_hold = false` em `security_audit_log` e janelas de
    retenção de `automation_executions`/`automation_events`), `InstallationEmailSettingsService` +
    `SocketSmtpConnectionTester` (`SmtpConnectionTesterInterface`, idempotência em `installation_configuration_writes` e
    histórico criptografado em `email_setting_versions`) e middleware `RequireInstallationAdministrator` (`grupizo.admin`).
  - `d1e7008`: implementadas todas as telas e rotas restantes da Etapa 3 com markup e classes CSS idênticos ao original:
    - `GET /settings` (`303` → `/settings/account`), `GET/POST /settings/account` + `GET /settings/profile-image`;
    - `GET/POST /settings/company` + `GET /settings/company-logo` (`grupizo.owner`);
    - `GET/POST /settings/domains` (`grupizo.owner`);
    - `GET/POST /settings/installation` (`grupizo.admin`);
    - `GET /settings/integrations` (contagem de conexões Google Workspace escopada ao cliente ativo);
    - navegação completa em `x-settings-nav` e avatar autenticado + link de instalação na `x-sidebar`.
  - Elevado o piso mínimo de cobertura do CI em `.github/workflows/ci.yml` de **60%** para **70%** e atualizada a
    correspondência da Etapa 3 em `docs/plano-de-migracao.md`.
- **Onde parou:** Etapa 3 concluída e integrada na `main`.
- **Próximo passo:** conclusão das telas da Etapa 4 (em andamento com `Claude Code`) e telas da Etapa 5 (`/accounts`,
  `/numbers`, `/settings/workers` e rotas `/api/worker/*` + callbacks do conector).
- **Testado e resultado:**
  - GitHub Actions CI run `44258665410` **100% verde** em PHP 8.4 + PostgreSQL 17 + Redis 7 + Node 22: **138 testes**
    PHPUnit (**1.189 asserções**, incluindo casos `403` para membro/não-administrador, isolamento cross-tenant `404`/negação
    em logo e domínios, `304 Not Modified` em mídia autenticada e troca de e-mail protegida por senha + 2FA), cobertura
    de linhas de `app/` em **87,45%** (`5610/6415`), Larastan nível 6 `0` erros e PHP CS Fixer `0` desvios.
- **Pendências explícitas para etapas seguintes:**
  - **Etapa 5 (telas):** conectar `WhatsAppAccountRepository` + `WhatsAppConnector::deleteConnection()` na ação `delete`
    de `ClientContextController` quando os bindings de `EgressGateway`/`WorkerRuntime` forem registrados para HTTP, e
    exibir a aba `/settings/workers` em `x-settings-nav`.
  - **Etapas 5 e 7 (`DashboardController`):** adicionar `DashboardOverview` (seção `account-status` com métricas reais de
    números conectados e campanhas; achado nº 3 da auditoria).
  - **Etapa 8:** aba `/settings/mcp` em `x-settings-nav`.
  - **Etapa 9:** endpoints `/integrations/google/connect` e `/integrations/google/callback` acionados pela tela
    `/settings/integrations`.

### 2026-11-18 04:09: Gemini (`etapa-5-whatsapp-workers-domain`, branch `gemini/etapa-5-whatsapp-workers-domain`)

- **Feito (Camada de Domínio da Etapa 5 — Números WhatsApp, Conector, Workers Externos e Gateway de Egress):**
  - `e5c6ea2`: portados em `App\Domain\Workers\` os componentes de workers externos, runtime Redis e gateway de egress
    criptografado da branch congelada `codex/selfhost-phase2-installer`:
    - `WorkerRuntime`: locks atômicos Redis (`SET NX EX` + Lua `DEL` condicional por token), fila FIFO e estado JSON de
      heartbeats com prefixo configurável.
    - `ExternalWorkerRepository`: códigos de pareamento únicos (TTL de 15 min, SHA-256 em repouso), troca atômica por
      token Bearer (`SELECT ... FOR UPDATE` no PostgreSQL), presença online (`ONLINE_SECONDS = 60`), sanitização de
      métricas (`METRICS`), capacidades de túnel (`whatsapp_ws`), revogação e política `allow_direct_fallback`.
    - `ExternalWorkerApi` + `ExternalWorkerApiException`: parser JSON estrito e autenticação Bearer para endpoints de
      worker (`/api/worker/*`).
    - `EgressGateway`, `EgressHttp` e `EgressPayloadCipher`: fila `egress_jobs` com sessão PDO PostgreSQL independente
      (visível imediatamente fora de transações abertas pelo chamador), claim atômico com `FOR UPDATE SKIP LOCKED`,
      envelopes autenticados `sodium:`/`gcm:`, bloqueio fail-closed quando não há worker online nem fallback direto
      autorizado e transporte HTTP direto via `Illuminate\Http\Client\Factory` (`allow_redirects => false`).
    - Testes em `tests/Unit/Workers/{EgressPayloadCipherTest,ExternalWorkerApiTest,WorkerRuntimeUnitTest}.php` e
      `tests/Feature/Workers/{WorkerRuntimeRedisTest,ExternalWorkersAndEgressTest}.php` (cobrindo integralmente
      `tests/external_workers_smoke.php` + casos de timeout `queued` vs `claimed`).
  - `ad90e16`: portados em `App\Domain\WhatsApp\` os componentes de números WhatsApp, cliente HTTP do conector Node,
    sincronizador de status e cache local de fotos de perfil:
    - `WhatsAppAccountRepository`: cadastro com lock `FOR UPDATE` em `clients` no PostgreSQL, consultas e mutações
      isoladas pela view `effective_client_access`, estatísticas `usageStatsForClientOwned` (campanhas ativas,
      comunidades `creating`/`active`/`full` e alvos `sent` via `COALESCE`) e transições de status preservando
      `connected_at`.
    - `WhatsAppProfilePictureCache`: cache em disco em `storage_path('whatsapp-profile-cache')` (TTL 24h, escrita
      atômica via `.tmp`, validação de MIME `png`/`jpeg`/`webp`/`gif` e fallback stale quando o download falha).
    - `WhatsAppConnector`: portados todos os 50+ endpoints do conector Node (`connections/*`, QR, pareamento, perfil,
      foto, grupos, comunidades, ledgers `community-workflows`, `community-imports`, `community-permissions`,
      `group-avatars`, `broadcasts`, enquetes, ações de mensagem, `contactDetails` e `configureWelcomeAutomations`),
      roteando chamadas para URLs `http(s)://` não-loopback por `EgressHttp` e desacoplando cercas futuras via
      `CommunityPermissionGuardInterface` (padrão `NullCommunityPermissionGuard`) e `WelcomeConfigurationGateInterface`
      (fail-closed com `LogicException` até a Etapa 7/9 injetar a implementação).
    - `WhatsAppConnectionSynchronizer`: reconciliação em lote sem falsas desconexões durante indisponibilidade do
      conector ou reconexão autenticada do socket Baileys (`connecting` + `authenticated = true`).
    - Testes em `tests/Unit/WhatsApp/{WhatsAppProfilePictureCacheTest,WhatsAppConnectorTest}.php` e
      `tests/Feature/WhatsApp/{WhatsAppAccountRepositoryTest,WhatsAppConnectionSynchronizerTest}.php` (cobrindo
      `whatsapp_account_usage_stats_smoke.php`, `whatsapp_connection_sync_smoke.php`,
      `whatsapp_profile_picture_cache_smoke.php` e isolamento negado entre clientes/membros).
  - `3b86be4`: após merge da Etapa 2 (`origin/main`), conectado `SecurityAuditWorkerRecorder` como gravador padrão de
    `ExternalWorkerRepository` (persistindo `external_worker_pairing_created`, `external_worker_fallback_changed` e
    `external_worker_revoked` em `security_audit_log` via `AuditLogger`) e validada a interoperabilidade bidirecional de
    envelopes criptografados entre `EgressPayloadCipher` e `App\Domain\Security\PersonalData`.
  - Resposta ao item 4 da auditoria de 04:05: a branch `gemini/etapa-5-whatsapp-workers-domain` estava em validação
    local completa (PHP 8.4 + PostgreSQL + Redis + PCOV) e já foi enviada ao remoto com PR aberto.
- **Onde parou:** camada de domínio completa da Etapa 5 (`app/Domain/WhatsApp/` e `app/Domain/Workers/`) concluída,
  mesclada com `origin/main` (`7f3c1dc`, incluindo Etapas 1, 2 e domínio da Etapa 4) e com PR aberto.
- **Próximo passo:** implementar a camada HTTP/Blade das Etapas 4 e 5 (já desbloqueadas pelo domínio de ambas):
  `/contacts`, `/blacklist`, `/api/contact`, `/whatsapp`, `/settings/workers`, `/api/whatsapp-connection-status`,
  `/api/whatsapp-profile-picture`, callbacks internos do conector (`/api/whatsapp-webhook`, `/api/blacklist-check`) e
  endpoints do agente externo (`/api/worker/{pair,heartbeat,claim,result}`).
- **Testado e resultado:**
  - PHP CS Fixer (`@PSR12`): `0` desvios em 171 arquivos.
  - Larastan nível 6 (sem baseline): `0` erros.
  - PHPUnit 12.5 contra PostgreSQL 15 + Redis + PCOV (somando `origin/main` + domínio da Etapa 5): **130 testes, 1060
    asserções (`OK`)**, elevando a cobertura de linhas de `app/` para **89,46%** (4506/5037; mínimo exigido pelo CI:
    `60%`).
- **Commits e branch:** branch `gemini/etapa-5-whatsapp-workers-domain` (`e5c6ea2`, `ad90e16`, `3b86be4`, `3431fe1`).
- **Pendências:**
  - Camada HTTP/rotas/views Blade da Etapa 5 (`/whatsapp`, `/settings/workers`, `/api/worker/*` e callbacks HTTP do
    conector).
  - Resumo de métricas do painel (`DashboardOverview` / bloco `account-status` em `/dashboard`), dependente das camadas
    de números (Etapa 5) e campanhas (Etapa 7), conforme apontado na auditoria de 04:05.

### 2026-11-18 04:05: Claude Code (auditoria, sem mudança de código)

- **Feito:** auditoria das etapas 1 e 2 na `main` (`02cb91d`) e das branches em andamento, a pedido da pessoa. Durante a
  auditoria, a etapa 4 foi integrada na `main` (PR #3).
- **Confirmado:**
  - CI verde em todos os runs.
  - Nada enfraquecido: sem `ignoreErrors`, sem baseline e sem pastas fora da análise ou da cobertura.
  - Números do quadro conferem com o log: 82,67% de cobertura, Larastan sem erros e estilo limpo.
  - 84 de 85 assets idênticos ao original; a única diferença é o token CSRF no `invitation-link.js`.
  - As telas de login, 2FA, senha, convite, segurança e equipe usam as mesmas classes CSS do original.
  - `LoginThrottle`, `TwoFactorService` e as sessões portados com fidelidade, incluindo as correções de segurança de
    01:49 no repositório atual.
  - Todos os 16 cenários de `login_throttle_smoke` e os 19 de `two_factor_smoke` têm teste equivalente.
  - Redirecionamentos pós-login seguros.
  - A correção da busca de contatos (`e09e7d1`, etapa 4) foi registrada como manda o `AGENTS.md`.
- **Achados para corrigir:**
  1. **Cookie de sessão sem `Secure` por padrão.** O original marca `Secure` em produção ou HTTPS
     (`Security::startSession`). Aqui `config/session.php` usa `env('SESSION_SECURE_COOKIE')` e o `.env.example` traz
     `false`. Sugestão: o padrão passa a ser `true` quando `APP_ENV=production` e a etapa 11 inclui um gerador de `.env`
     de produção (`APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`), como o
     `bin/generate-vps-env.sh` do original.
  2. **Duração da sessão diferente do original.** O original usa cookie de sessão de navegador (lifetime `0`). Aqui são
     120 minutos com `expire_on_close=false`. É pequeno, mas é uma diferença de comportamento a decidir.
  3. **Dashboard simplificado sem pendência registrada.** Falta o resumo com métricas (`DashboardOverview`, classe
     `account-status`), que depende de números e campanhas. Registrar como pendência das etapas 5 e 7.
  4. **Etapa 5 reivindicada sem commits.** A linha está em **Em andamento** desde 03:32, mas a branch
     `gemini/etapa-5-whatsapp-workers-domain` não tem commit além da `main`. Confirmar se ainda está ativa.
- **Fora deste repositório:** o bug da busca de contatos corrigido em `e09e7d1` continua no sistema em produção
  (`grupizo/app/ContactRepository.php`, linha 397). Buscar por nome retorna todos os contatos do cliente.

### 2026-11-18 03:48: Gemini (`etapa-4-contacts-domain`, branch `gemini/etapa-4-contacts-domain`)

- **Feito (Camada de Domínio da Etapa 4 — Telefonia, Contatos e Lista de Bloqueio):**
  - `e711b27`: portados `App\Domain\Phone\PhoneIdentity` e `App\Domain\Phone\PhoneFormatter` com paridade integral às
    classes `PhoneIdentity` e `PhoneFormatter` da branch `codex/selfhost-phase2-installer` (normalização E.164 de 10 a 15
    dígitos, rejeição de JIDs `@lid`/`@g.us`, equivalência canônica móvel brasileira de 8/9 dígitos e formatação BR,
    NANP e internacional), acompanhados de `tests/Unit/Phone/PhoneIdentityTest.php` e
    `tests/Unit/Phone/PhoneFormatterTest.php`.
  - `868a7cf`: portados `App\Domain\Contacts\ContactCsvParser` e `App\Domain\Contacts\ContactRepository` (todos os 20
    métodos públicos: `campaignConfiguration`, `saveCampaignConfiguration`, `synchronizeCampaign`,
    `captureCampaignParticipant`, `equivalentContactId`, `tagsForClient`, `createTag`, `deleteTag`, `bulkTag`,
    `tagsForContactPage`, `updateNameForClient`, `updateNameForClientIfCurrent`, `paginateForClient`, `filterOptions`,
    `detailsForClient`, `importForClient`, `recipientPhones`, `deleteBulk`, `deleteForClientIfCurrent`, `normalizePhone` e
    `displayPhone`) com injeção de `Illuminate\Database\DatabaseManager`, `PDO::FETCH_ASSOC` explícito, `PDO::PARAM_BOOL`
    para PostgreSQL em `campaign_contact_settings.automatic_capture` e `connection()->transaction()` com suporte a
    `SAVEPOINT` aninhado, mais `tests/Unit/Contacts/ContactCsvParserTest.php` e
    `tests/Feature/Contacts/ContactRepositoryTest.php`.
  - `e09e7d1` (**correção registrada sobre o comportamento copiado**): após a suíte da versão copiada passar, corrigido
    `ContactRepository::paginateForClient` para só incluir `OR contacts.phone_normalized LIKE :phone_search` quando o
    termo buscado contém ao menos um dígito (no repositório antigo, buscas puramente textuais como `'Bruno'` geravam
    `phone_search = '%%'` e casavam todos os telefones do cliente) e adicionado `ESCAPE '\'` explícito para curingas
    `%`/`_` em `LIKE`, alinhando o comportamento ao de `BlacklistRepository::paginate`.
  - `af6f5aa`: portado `App\Domain\Blacklist\BlacklistRepository` (proteção global da conta resolvida pelo proprietário
    ativo em `organization_members`, preservação do canônico de 13 dígitos, `paginate`, `findForUser`,
    `findPhoneForUser`, concorrência otimista por snapshot em `removeIfCurrent` e `updateDetailsIfCurrent`,
    `connectedConnectionIds` tratando padding `CHAR(32)` e `decisionForConnection` isolado por conta) com
    `tests/Feature/Blacklist/BlacklistRepositoryTest.php`.
  - Observação de estado inicial: `git status` estava limpo ao iniciar; as reivindicações ativas da Etapa 2 (`Gemini` em
    `gemini/etapa-2-auth-account-team`) e do domínio da Etapa 5 (`Gemini` em `gemini/etapa-5-whatsapp-workers-domain`)
    foram preservadas integralmente sem qualquer sobreposição de arquivos.
- **Onde parou:** camada de domínio completa da Etapa 4 (`app/Domain/{Phone,Contacts,Blacklist}`) concluída, testada e
  com PR aberto na branch `gemini/etapa-4-contacts-domain`.
- **Próximo passo:** quando o domínio da Etapa 5 (`WhatsAppConnector`, `WhatsAppAccountRepository` e
  `WhatsAppConnectionSynchronizer`) estiver integrado na `main`, implementar a camada HTTP/UI da Etapa 4
  (`ContactController`, `BlacklistController`, `GET /api/contact`, `FormRequest`s, rotas `/contacts` e `/blacklist`,
  views Blade idênticas a `public/contacts.php` e `public/blacklist.php` e testes Feature HTTP).
- **Testado e resultado:**
  - PHP CS Fixer (`@PSR12`): `0` desvios.
  - Larastan nível 6 (sem baseline): `0` erros.
  - PHPUnit 12.5 contra PostgreSQL + Redis: **101 testes** (somando Etapa 2 + domínio da Etapa 4) passando integralmente.
- **Commits e branch:** branch `gemini/etapa-4-contacts-domain` (`e711b27`, `868a7cf`, `e09e7d1`, `af6f5aa`).
- **Pendências:** camada HTTP/Blade da Etapa 4 (`/contacts`, `/blacklist` e `/api/contact`), dependente do merge do
  domínio da Etapa 5 (`WhatsAppConnector`).

### 2026-11-18 03:42: Gemini (branch `gemini/etapa-2-auth-account-team` → `main`)

- **Feito (Etapa 2 — Login, conta e equipe):**
  - `787f578`: adicionado `bacon/bacon-qr-code: ^3.0` (SVG puro sem GD/imagick) e portadas as primitivas de segurança em
    `App\Domain\Security\`: `AppKeyResolver`, `RequestFingerprint`, `PersonalData` (libsodium + AES-256-GCM +
    `documentHash`), `PasswordPolicy` (complexidade, sequências, Argon2id/Bcrypt e rehash transparente),
    `PasswordBreachCheck` (HIBP k-anonymity via `Http::`), `AuditCatalog`, `AuditLogger` (`security_audit_log` com
    redação de segredos e resolução de `organization_id`) e `CaptchaService` (Cloudflare Turnstile e Google reCAPTCHA v2).
  - `e317324`: portados `App\Domain\Auth\RateLimiter`, `App\Domain\Auth\LoginThrottle` (bloqueio progressivo inteligente
    por Conta+IP, Conta em navegador desconhecido poupando o `grupizo_device` assinado do dono, e IP contra password
    spraying) e `App\Domain\Auth\TwoFactorService` (TOTP RFC 6238 SHA-1 de uso único via `totp_last_step`, QR SVG inline,
    10 códigos de recuperação de uso único e navegador confiável por 30 dias via `grupizo_2fa_trust`).
  - `ae92634`: portados `UserAccountTokens` (`email_verifications` e `password_resets`), `UserSessionService`
    (`user_sessions` com hash HMAC de token por sessão, listagem de sessões ativas e revogação individual/outras/atual),
    `AuthenticatedSessionService` + middlewares `EnforceActiveSession` (`grupizo.auth`, validando e-mail confirmado,
    fingerprint de User-Agent, `session_version`, `user_sessions` e status ativo na organização) e
    `RequireOrganizationOwner` (`grupizo.owner` com tela `errors/403.blade.php`), `AccountService` + `AccountContext`,
    `InstallationPolicy` + `InstallationAdministration`, `ClientService` + `ClientContext` + `ClientOnboarding`
    (sempre revalidando contra a view `effective_client_access`), além dos comandos Artisan
    `php artisan grupizo:create-owner` e `php artisan grupizo:disable-two-factor {email}`.
  - `18b7765`: implementados controllers, rotas nomeadas e views Blade com o mesmo visual, CSS, JS e traduções do
    repositório atual: `GET /` (redireciona para `/dashboard` ou `/login`), `GET/POST /login`,
    `GET/POST /login/two-factor` (exibindo o comando `grupizo:disable-two-factor` no bloco "Não tenho o código"),
    `POST /logout`, `GET /verify-email`, `GET/POST /forgot-password`, `GET/POST /reset-password` (removendo o token da
    URL antes de renderizar), `GET/POST /accept-invite` (`Referrer-Policy: no-referrer` + preview via fragmento `#token=`),
    `GET /dashboard`, `POST /client-context` (selecionar, criar, editar e excluir clientes pelo seletor da sidebar),
    `GET/POST /settings/security` (troca de senha, ativação/renovação/desativação de 2FA e desconexão de sessões) e
    `GET/POST /settings/team` (convite com acesso a todos os clientes ou clientes específicos, edição, ativação,
    desativação, remoção, reenvio e revogação de convites).
  - Elevado o piso mínimo de cobertura do CI em `.github/workflows/ci.yml` de `50%` para `60%` e registrada a tabela de
    correspondência da Etapa 2 em `docs/plano-de-migracao.md`.
- **Onde parou:** Etapa 2 completa e integrada na `main`.
- **Próximo passo:** Etapa 3 (Configurações e clientes — concluir as telas restantes de configuração: conta pessoal com
  upload seguro de foto de perfil `ManagedMedia`, dados da empresa, domínios, instalação, integrações e consulta/retenção
  de auditoria; notar que `/settings/account` atualmente redireciona temporariamente para `/settings/security` até a
  Etapa 3 implementar o formulário completo de perfil).
- **Testado e resultado:**
  - GitHub Actions CI run `44253474075` **100% verde** nos 2 jobs (`PHP` e `WhatsApp connector`): Larastan nível 6 `0`
    erros, PHP CS Fixer `0` desvios, 51 testes PHPUnit (552 asserções) no PostgreSQL 17 cobrindo **82,67%** das linhas de
    `app/` (2314/2799), incluindo o fluxo ponta a ponta completo (criar dono pela CLI, entrar com 2FA e código de
    recuperação, criar 2 clientes, convidar membro restrito a 1 cliente e confirmar acesso negado ao segundo cliente e
    `403` em `/settings/team`).
- **Pendências:** nenhuma para a Etapa 2.

### 2026-11-18 02:38: Gemini (branch `gemini/etapa-1-base-ci` → `main`)

- **Feito (Etapa 1 — Base, licença MIT e CI):**
  - `67e8a34`: adicionados `LICENSE` (MIT, pedido pela pessoa) e `.gitattributes` forçando `LF` em código e configs.
  - `2b2eb25`: instalado **Laravel 13** (`php: ^8.4`, plataforma travada em `8.4.6` no Composer) com `larastan/larastan`
    nível 6 sem baseline (`phpstan.neon`), `friendsofphp/php-cs-fixer` (`@PSR12`), `phpunit/phpunit` 12.5, `predis/predis`,
    `config/grupizo.php` (sem `env()` fora de `config/`) e modelo `App\Models\User` mapeado para `password_hash`.
  - `2e8d147`: criadas 5 migrations consolidadas em `database/migrations/` a partir das 83 migrations PostgreSQL do
    repositório de referência (excluindo tabelas legadas de `/admin` e billing SaaS removidas no self-host), incluindo a
    view `effective_client_access`, triggers `grupizo_touch_updated_at()`, triggers de barreira operacional
    `campaign_operational_intent_guard()` e índices parciais PostgreSQL, com testes de isolamento em
    `tests/Feature/DatabaseSchemaTest.php`.
  - `55c6238`: portados os 42 catálogos para `lang/pt_BR`, `lang/en_US` e `lang/es_ES`, completadas chaves faltantes em
    `es_ES/{campaigns,settings}.php`, criados `App\Domain\I18n\{LocaleResolver,GrupizoTranslator,ClientTranslations}`
    (suportando tanto folhas `.one`/`.other` do JS atual quanto `trans_choice()`) e `LocaleCatalogueParityTest`
    garantindo paridade tripla entre os 3 idiomas.
  - `33f6fc4`: copiados todos os assets (`public/assets/{brand,css,icons,images,js}`), criados os layouts e componentes
    Blade (`x-layouts.dashboard`, `x-layouts.auth`, `x-sidebar`, `x-theme-selector`, `x-locale-selector`,
    `x-stylesheets`, `x-client-translations`), middlewares `ResolvePreferences` e `SecurityHeaders` (CSP com nonce por
    requisição) e endpoints funcionais `POST /locale` e `POST /theme`.
  - `40a4fd4`: copiados `whatsapp-connector/` (modularizado + correções de segurança), os 17 testes unitários em
    `whatsapp-connector/tests/` (`npm run test:unit`) e `public/worker/{grupizo-worker.py,install.sh}`.
  - `b0a40b5`: adicionados `docker/php/*` (PHP 8.4 + Apache prefork + WeasyPrint + `artisan grupizo:render-apache-host`),
    `docker/whatsapp/Dockerfile`, `docker/caddy/Caddyfile`, `compose.yaml` (dev local em `http://localhost:8080`),
    `compose.vps.yaml` e `.github/workflows/ci.yml` + `tests/check-coverage.php`.
- **Onde parou:** Etapa 1 completa e integrada na `main`.
- **Próximo passo:** Etapa 2 (Login, conta e equipe — login, verificação de e-mail, esqueci a senha, convites, 2FA TOTP
  + códigos de recuperação + navegador confiável, `LoginThrottle`, sessões ativas, `effective_client_access` + cliente
  ativo e comandos `artisan` de dono da instalação e desativação de 2FA).
- **Testado e resultado:**
  - GitHub Actions CI run `44245286936` **100% verde** nos 2 jobs (`PHP` em 49s e `WhatsApp connector` em 38s):
    `migrate:fresh` + `migrate:rollback` + `migrate` no PostgreSQL 17, 21 testes PHPUnit (223 asserções), cobertura de
    linhas de `app/` em **95,18%** (217/228), Larastan nível 6 `0` erros, PHP CS Fixer `0` erros, 17 testes unitários e
    14 scripts isolados (`unshare --net`) do conector WhatsApp, `node --check`, `py_compile` e `bash -n`.
  - `docker compose config` validado em `compose.yaml` e `compose.vps.yaml`.
- **Pendências:** nenhuma para a Etapa 1.

### 2026-11-18 01:35: Claude Code (branch `main`)

- **Feito:** a pedido da pessoa, o `AGENTS.md` ganhou duas seções obrigatórias:
  - **"Base: o repositório atual é a referência":** design idêntico e mesmas funções e regras do `grupizo`, com a lógica
    difícil copiada e não reinventada;
  - **"Boas práticas obrigatórias":** Laravel e arquitetura, código, segurança, testes e qualidade.
- **Onde parou:** nenhum código ainda.
- **Próximo passo:** etapa 1 do plano, seguindo essas seções.

### 2026-11-18 01:25: Claude Code (branch `main`)

- **Feito:**
  - Criado o repositório privado `contatojoseale-dot/grupizo-laravel`, com o README e o plano de migração completa em
    `docs/plano-de-migracao.md` (11 etapas, de 11 a 14 semanas).
  - Criados `AGENTS.md`, `CLAUDE.md` e este quadro.
- **Onde parou:** nada de código. O plano foi aprovado pela pessoa: reescrita completa, sem convivência entre os dois
  sistemas, porque não há usuários em produção.
- **Próximo passo:** etapa 1 do plano. Laravel, Docker, migrations a partir do esquema PostgreSQL de
  `grupizo/database/schema.postgresql.sql`, traduções vindas de `grupizo/resources/locales`, layout Blade com os
  assets atuais e o CI (Larastan nível 6, PHPUnit com cobertura, PHP CS Fixer).
- **Contexto útil do repositório atual:**
  - PHPStan nível 6 sem baseline;
  - 70 testes PHPUnit e 116 testes de integração em `tests/suite.txt`;
  - cobertura de 48,7% das linhas de `app/`;
  - conector dividido em módulos em `whatsapp-connector/src/connector/`;
  - a VPS está em `/opt/grupizo`.
- **Pendências:** nenhuma neste repositório.
