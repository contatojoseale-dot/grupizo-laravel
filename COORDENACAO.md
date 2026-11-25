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
  branch `codex/selfhost-phase2-installer`). Continua congelado como referência de comportamento. A instalação na
  VPS foi substituída pelo Laravel em `/opt/grupizo-laravel`; cópia do legado preservada para recuperação.

## Em andamento

Uma linha por tarefa reivindicada. Remova a sua quando terminar.

| Agente | Desde | Branch | Área ou arquivos | Objetivo |
|---|---|---|---|---|
| Claude Code | 2026-11-25 14:42 | `claude/admiring-galileo-gxz1s2` | Avisos com ícone de texto (`.alert`, `auth-alerts`, notas "!" das campanhas), `components/feedback.css` | Avisos de erro/sucesso estilizados também no login e ícones Lucide no lugar de "!" e "✓" |
| Codex (Etapa 11) | 2026-11-25 14:05 | `codex/etapa-11-troca-vps` | VPS e homologação Laravel | Corte em serviço e validado; faltam primeiro login/2FA, pareamentos e testes autenticados. |

## Perguntas abertas

Perguntas que só a pessoa pode responder. Quem resolver, registra a resposta e move para o Diário.

- **Claude Code, 2026-11-25 04:27 (respondida em 2026-11-25 12:02):** worker de fila na VPS. Resposta da pessoa: deixar
  para a troca da VPS; até lá CSV e sincronização de grupos continuam na requisição, com feedback visual.

## Diário

Entradas novas no topo. Escreva para outra IA que nunca viu a conversa.

### 2026-11-25 14:35: Codex (branch `codex/etapa-11-troca-vps`)

- **Corte concluído:** backup final com PostgreSQL, storage, Redis e configuração verificado. A árvore antiga saiu
  de `/opt/grupizo` e ficou no backup; contêineres e cinco volumes legados removidos. A instalação limpa não
  reaproveitou o banco antigo. O contêiner alheio `gl-pg` permaneceu em execução.
- **Versão:** `d57f682` (PRs #41–#43), mais correções de instalação: `intl` no estágio Composer, permissão pública
  nos manifestos do Composer, contexto Docker sem .env e URLs efetivas dos callbacks no override Compose local.
  Imagem do PHP: `sha256:fedd80e786e24d7b4958bf16998d08040d754bcca3aa67a1d3813c2fd5d555f2`.
- **Operação:** migration saiu 0; app, PostgreSQL, Redis e WhatsApp saudáveis; queue-worker, scheduler e
  email-worker com processos ativos; Caddy sem portas publicadas. Tunnel sem DNS/rota remota alterados, usando
  Caddy como origem pela rede dedicada. Mantida também a conexão Docker antiga no Tunnel: removê-la resultou em
  502; a conexão foi reanexada e só o novo conector reiniciado; três respostas públicas sem cache deram 200.
- **Configuração:** chaves de instalação novas e Turnstile novo. Proprietário inicial criado pelo Artisan. SMTP
  ficou sem envio por decisão da pessoa. Logs preservam uma falha histórica de permissão do primeiro bootstrap;
  nenhuma outra ocorrência de erro na checagem pós-correção.
- **Testes:** login público HTTP 200 com Turnstile/CSRF, oito rotas de smoke presentes e PDF sintético válido na
  imagem. Login com 2FA, criação de campanha, agendamento e enquete na central, link de campanha, execução de
  webhook, disparo MCP, importação CSV com progresso, sincronização de grupos e PDF pelo painel ainda não
  executados na instalação nova. Faltam primeiro login e TOTP, leitura de dois QR Codes, reinstalação de Teste 1
  no host do worker e reconexão OAuth no Claude.

### 2026-11-25 14:16: Codex (branch `codex/etapa-11-troca-vps`)

- **Feito:** criada e validada réplica do mesmo Tunnel com arquivo protegido independente de `/opt/grupizo`, mesma
  imagem e mesma rota. Quatro conexões registradas, sem reinício. Conector original segue ativo; sem mudança de DNS ou
  configuração do Tunnel no painel.
- **Feito:** cópia privada da `main` pré-corte (`164a68a`) transferida como bundle Git e validada por SHA-256.
- **Ponto de parada:** SMTP não está configurado no legado (nem variável de credencial, nem configuração ativa no banco).
  Legado saudável, rota pública `/health.php` retornou 200. Não houve parada, remoção, instalação ou testes ponta a ponta.

### 2026-11-25 14:12: Codex (branch `codex/etapa-11-troca-vps`)

- **Confirmado em leitura:** o domínio do legado é `grupizoo.grupizo.com.br`; a configuração mais recente recebida
  pelo conector envia o hostname explícito e o fallback ao serviço `app:80`, não ao Caddy. O bind da credencial
  continua dentro de `/opt/grupizo`; a cópia no backup coincide com o arquivo em uso.
- **Ponto de parada:** nada foi parado, removido ou alterado na VPS. A instalação nova não começou. A troca exige
  um conector capaz de reiniciar sem depender do diretório antigo e a confirmação do destino do domínio no corte.

### 2026-11-25 14:08: Codex (branch `codex/etapa-11-troca-vps`)

- **Base:** `045e954`, com os PRs #41, #42 e #43 presentes; reivindicação em `e8fdb8f`.
- **Feito:** dump PostgreSQL 17.11, arquivo de `/opt/grupizo` (inclui a configuração) e cópias dos volumes de
  storage (uploads e sessões WhatsApp), Caddy e Redis em diretório privado fora da árvore do legado.
- **Verificado:** `pg_restore --list` e leitura integral para descarte (136 entradas TABLE DATA); `gzip -t` e
  abertura dos arquivos, presença da configuração e de cinco diretórios de uploads, Redis RDB validado e SHA-256
  conferido. Não foi executada restauração em banco.
- **Ponto de parada:** app, PostgreSQL e Redis saudáveis; Caddy e Tunnel seguem em execução. Nada foi parado,
  removido ou publicado. O Tunnel tem um arquivo montado a partir da instalação legada e deve ser preservado no corte.
- **Pendente:** decisão da pessoa sobre remoção; preflight final, instalação limpa, troca de origem, configuração e
  todos os testes de ponta a ponta ainda não executados.

### 2026-11-25 13:50: Claude Code (branch `claude/admiring-galileo-gxz1s2`)

- **Pedido da pessoa:** padronizar o design do painel (cards e blocos de tamanhos diferentes entre as telas). As
  capturas que ela mandou eram da VPS; na versão Laravel a largura do contêiner já era a mesma desde o PR #40, então o
  trabalho foi nos elementos internos.
- **Feito:** `3c6e109` Contas e Números sem rótulo acima do título e sem `max-width: 1180px` na barra, no estado vazio e
  no painel de conectar WhatsApp. `b7075fd` novo `components/page-patterns.css` (último CSS do layout do painel):
  cabeçalho alinhado pelo topo, descrição de 14 px até 70ch, caixas de números iguais, botões e selects de filtro com
  44 px, estados vazios com 280 px de altura mínima; o vazio de Automações usa o botão azul. `ddda744`
  `docs/padroes-de-pagina.md` e regra "Padrões de página" no `AGENTS.md`.
- **Medido no Playwright:** antes, título entre 48 e 72 px do topo, descrição de 10 a 15 px, botões de 36 a 48 px,
  campos de 38 a 46 px, vazios de 218 a 380 px. Depois, título a 48 px em 10 telas, descrição de 14 px, botões e
  campos de 44 px, vazios de 280 px. Sem rolagem horizontal em 375/768/1440 px nos temas `dark` e `sky`, sem erros de
  JavaScript. Capturas em `.impeccable/review/` (fora do git).
- **Testado:** suíte completa sem falhas, Larastan e CS limpos. Teste novo: `PagePatternsTest`.
- **Coordenação:** a `main` com o PR #42 (Codex, ferramentas de desenvolvimento) foi mesclada nesta branch; o
  `AGENTS.md` uniu sem conflito as duas mudanças (seção "Padrões de página" e as do Codex).
- **Pendente:** rótulos em maiúsculas dentro de diálogos ficaram (o texto muda por JavaScript ou indica um passo real).

### 2026-11-25 13:29: Codex (branch `codex/ecossistema-desenvolvimento`)

- **Feito:** catálogo e manifesto de skills, MCPs locais de Boost e Playwright, JSCPD, Impeccable manual sem hooks e 12 skills Grupizo. Veja `docs/development/skills-catalog.md`.
- **Coordenação:** base atualizada após o PR #41; preservados o lock do Boost, a demo e as regras de feedback. Nenhuma mudança de aplicação, CI operacional, VPS ou banco real.
- **Validado localmente:** Larastan, estilo do config, inventário de skills, smoke MCP e auditorias Composer/npm. A suíte Windows não substitui o CI PostgreSQL. Os MCPs de projeto precisam da aprovação de confiança no Codex; teste no Claude Code depende do cliente.

### 2026-11-25 13:09: Claude Code (branch `claude/admiring-galileo-gxz1s2`)

- **Pedido da pessoa:** feedback visual como estrutura da Grupizo (botões com texto, skeletons, progresso real,
  anéis, overlay, toasts, central de tarefas, microinterações, estados obrigatórios, demo, regras no `CLAUDE.md`).
  Plano em `docs/plano-feedback-visual.md`; decisões dela: central e demo aprovadas, fila fica para a troca da VPS,
  skeleton só onde há requisição, consulta periódica em vez de Reverb.
- **Feito (commits nesta ordem):**
  - `dd3f570` botões de envio com `data-busy-label` (vocabulário em `common.feedback.actions`, 3 idiomas);
    `BusyLabelsTest` exige rótulo em todo botão de envio com texto.
  - `c131732` anel (`x-feedback.circular`), overlay local, estados vazio/erro/sem conexão (`x-feedback.state`,
    `GrupizoFeedback.state/errorState`), status (`x-feedback.status`), toast "processando" com `update()`, ícones
    Lucide nos toasts, spinner a 900 ms.
  - `aa7ff67` `/dev/feedback` (só `app()->isLocal()`), com correções do botão ocupado achadas nela.
  - `3ec2b33` áreas assíncronas restantes no feedback global (listas do WhatsApp com skeleton em grid e nova
    tentativa, contagem de membros, tag do engajamento, convites, editor de automações via `automation-editor/api.js`,
    status de conexão, progresso de operação). POSTs de adicionar número e apagar/reenviar disparo ficam com `fetch`
    direto, comentado: abortar pode marcar como falha uma ação já gravada.
  - `88ba085` ~350 durações e as curvas de 26 CSS nos tokens de movimento.
  - `9e79864` View Transitions e `972edc9` revertidas: descarte instável com `InvalidStateError` a cada navegação
    (investigação no plano).
  - `a36ba03` central de tarefas: `App\Domain\Tasks\BackgroundTasks` (disparos e enquetes, filtro
    `effective_client_access` + cliente atual, contagem agregada, ao vivo para em andamento), `GET /tasks`, painel no
    menu lateral, índice novo em `campaign_broadcasts.updated_at`.
  - `37f2114` catálogo em `docs/feedback-visual.md`, regras no `CLAUDE.md` e no `AGENTS.md`.
- **Testado:** suíte completa sem falhas (avisos são a falta de `.env` no contêiner), Larastan e CS limpos,
  `node --check` em todos os JS. Testes novos: `BusyLabelsTest`, `DevFeedbackPageTest`, `TaskCenterTest`, casos novos em
  `FeedbackSystemTest`. Playwright: carregando, sucesso, erro HTTP, timeout, queda, offline, rede 3G, operações
  simultâneas, envio duplicado, navegação durante upload, recarga com tarefa em andamento, 375/768/1440 px, temas
  `dark` e `sky`, movimento reduzido; central conferida com disparo real na base de desenvolvimento (60% = 3 de 5,
  toast ao concluir). Capturas em `.impeccable/review/` (fora do git).
- **Pendente:** fase 8 (Jobs para CSV e sincronização de grupos, quando a VPS tiver `queue:work`); outros tipos de
  tarefa na central (modelo e configuração de Comunidades, criação de grupos) se a pessoa quiser; retomar View
  Transitions a partir do que está no plano.

### 2026-11-25 04:27: Claude Code (branch `claude/admiring-galileo-gxz1s2`)

- **Pedido da pessoa:** sistema global e padronizado de feedback visual com as skills Interaction Design, Loading
  States, Motion Design e Laravel Boost; auditoria de todas as operações assíncronas; testes no Playwright; regra
  obrigatória no CLAUDE.md.
- **Feito:**
  - `1a871ed` Laravel Boost 2.10 (dev) com skills em `.claude/skills` (sem a de Laravel Cloud). Diretrizes não
    instaladas para não sobrescrever o `AGENTS.md`. `config/boost.php` desliga o vigia de logs do navegador, que viola o
    CSP.
  - `dc0344d` Sistema global: `components/feedback.css` (tokens `--motion-*`, `--ease-*`, `--feedback-*`, spinner,
    skeleton, barra, faixa de navegação, botão ocupado), `public/assets/js/feedback.js` (`GrupizoFeedback`), API
    `GrupizoToast.show` em `toasts.js` (contêiner `popover` para aparecer sobre diálogos), middleware
    `UploadProgressRedirects`, componentes `x-feedback.{spinner,progress,skeleton}`, chaves `common.feedback.*` nos
    3 idiomas. `form-submit-feedback.js` foi absorvido e removido.
  - `b0ab20b` Telas migradas: gaveta de contato, histórico de disparos, enquetes, engajamento, progresso de operação,
    Workers, alertas do editor de automações, spinners unificados em `gz-spin`, links de PDF com `download`.
  - `6914ec8` Regra "Feedback visual obrigatório" no `AGENTS.md` (o `CLAUDE.md` só importa o `AGENTS.md`).
- **Leia antes de mexer em tela:** `docs/feedback-visual.md` (API, tokens, regras, auditoria e pendências). Formulário
  que envia por `fetch` deve chamar `preventDefault` no próprio `submit`. O CSP bloqueia `style` inline: valor inicial
  de barra vai em `data-progress`.
- **Testado:** Playwright, 18 cenários passando: upload com porcentagem real crescente e um único POST com cliques
  repetidos, sucesso após o redirecionamento, skeleton e conteúdo, erro HTTP, falha de conexão, timeout (relógio
  adiantado), offline e volta, faixa de navegação (vídeo e verificação síncrona), link de download, upload falhando
  com 413, rede e 500 (formulário liberado, arquivo preservado, toast visível sobre o diálogo) e movimento reduzido.
  Suíte completa sem falhas (os avisos são a falta de `.env` no contêiner), Larastan e CS limpos, `node --check` em
  todos os JS. Testes novos: `FeedbackSystemTest`, `UploadProgressRedirectsTest`. `ContactRepositoryTest` passou a
  contar 20 chaves no `contacts.js` (saiu `contacts.bulk.processing`).
- **Pendente:** demais `fetch` de `campaign-detail.js` e do editor de automações ainda sem `GrupizoFeedback.request`
  (lista em `docs/feedback-visual.md`); pergunta sobre worker de fila em Perguntas abertas.

### 2026-11-25 04:01: Claude Code (branch `claude/admiring-galileo-gxz1s2`)

- **Pedido da pessoa:** instalar as skills `interaction-design`, `loading-states` e `motion-design` e rodar
  `/impeccable animate`. Antes disso, PR #40 (auditoria de layout) mesclado e branch reiniciada a partir da `main`.
- **Diagnóstico:** o painel já tinha movimento de estado em diálogos (`@starting-style` em `themes.css`), toasts,
  gavetas, ícones do menu e spinners de sincronização, todos com movimento reduzido. Faltavam dois pontos: o envio de
  formulário (POST com recarga, sem sinal e com reenvio no segundo clique) e o olho da senha (troca seca de ícone).
- **Feito:** `07403d1` `public/assets/js/form-submit-feedback.js` nos dois layouts. No `submit` (só se nenhum outro
  script chamou `preventDefault`, sem `method=dialog` e sem `target` externo) o formulário recebe `aria-busy` e
  `data-submitting`, e um segundo envio é bloqueado. Depois de 200 ms o texto do botão some (cor inline transparente,
  120 ms) e um anel em `.submit-busy-indicator` entra a partir de 120 ms, na cor do texto, sem mudar a largura.
  `pageshow` limpa tudo. Com movimento reduzido o anel é parado e pontilhado. CSS no fim de `components/forms.css`.
  `10d1218` olho da senha com troca por opacidade e escala (160 ms) em `pages/auth.css` e `pages/settings.css`.
- **Para quem criar formulário novo:** não precisa fazer nada. Formulário que envia por `fetch` deve chamar
  `event.preventDefault()` no próprio `submit`, senão recebe o estado de envio.
- **Testado:** Playwright com a resposta atrasada (1 POST por envio mesmo com segundo clique) e com a página mantida
  viva para quadros a cada ~33 ms: largura fixa, texto e anel nunca sobrepostos, sem quadro vazio no reduzido, `pageshow`
  limpa o estado, olho nos dois sentidos e com clique duplo. Revisor de movimento do impeccable: duas correções pedidas
  (sobreposição e quadro vazio), aplicadas, veredito final "ship". Suíte completa (581 testes, sem falhas; os avisos são
  a falta de `.env` no contêiner), Larastan e CS limpos, `node --check` em todos os JS. Teste novo:
  `tests/Feature/FormSubmitFeedbackTest.php`.
- **Pendente:** nada desta tarefa. As capturas ficam em `.impeccable/review/motion/` (fora do git).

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

