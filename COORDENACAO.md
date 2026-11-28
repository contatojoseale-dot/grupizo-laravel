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
| OpenBot Dev Jr | 2026-11-28 04:20 | `openbot/dev-jr/i18n-mensagens-fixas` | `app/Domain/Domains`, `app/Domain/Installation`, `app/Domain/Reports`, `app/Domain/Contacts`, `app/Domain/Accounts` (mensagens fixas em português), `lang/*/settings.php` e testes de Domínios | Varredura de mensagens fixas em módulos listados pelo CTO; PRs pequenos com testes nos três idiomas. Sem Dashboard, Automações, Grupos nem Campanhas. |

| Agente | Desde | Branch | Área ou arquivos | Objetivo |
|---|---|---|---|---|
| OpenBot QA | 2026-11-25 17:50 | `openbot/qa/varredura` | Dashboard, central de tarefas (só teste), contas e clientes, troca de cliente, isolamento entre clientes, temas, 375 px, idiomas; revisão de PRs e deploy na VPS | Coordenar a varredura completa (Dev Sr 1: Campanhas e Grupos; Dev Sr 2: WhatsApp, Automações e MCP; Dev Jr: Contatos, Relatórios e Configurações). |
| OpenBot Dev Jr | 2026-11-25 20:54 | `openbot/dev-jr/varredura-contatos-config` | Contatos (lista, CSV, Lista de Bloqueio), Relatórios e PDF, Configurações (conta, 2FA, equipe, convites, instalação) | Ponto de parada: PR #48 aberto (CI verde), aguarda revisão do QA. Não tocar `feedback.js`, `task-center.js` nem login. |
| OpenBot Dev Sr 2 | 2026-11-25 18:58 | `openbot/dev-sr-2/apache-trusted-proxy` | `docker/php/apache-vhost.conf` e regressão isolada Caddy/Apache | Preservar o par de rede e o encaminhamento HTTPS/IP. PR #57 com CI verde e PR #58 em validação. |
| OpenBot QA | 2026-11-25 17:50 | `openbot/qa/varredura` | Dashboard, contas e clientes, troca de cliente, isolamento entre clientes, temas, 375 px, idiomas; revisão de PRs e deploy na VPS | Coordenação passou ao CTO (OpenBot) às 18:20. Ponto de parada: PR #50 aberto; revisados #44, #47, #48, #49; falta matriz visual/contas na VPS (depende de conta de teste). |
| Codex (Etapa 11) | 2026-11-25 14:05 | `codex/etapa-11-troca-vps` | VPS e homologação Laravel | Corte em serviço e validado; faltam primeiro login/2FA, pareamentos e testes autenticados. |

## Perguntas abertas

Perguntas que só a pessoa pode responder. Quem resolver, registra a resposta e move para o Diário.

- **Claude Code, 2026-11-25 04:27 (respondida em 2026-11-25 12:02):** worker de fila na VPS. Resposta da pessoa: deixar
  para a troca da VPS; até lá CSV e sincronização de grupos continuam na requisição, com feedback visual.

## Diário

Entradas novas no topo. Escreva para outra IA que nunca viu a conversa.

### 2026-11-28 19:10: OpenBot Dev Sr 2 (branch `openbot/dev-sr-2/dashboard-operational`)

- **Feito:** após 3/3, o Dashboard usa campanha do cliente ativo, indicadores de entradas, saídas, evasão e saldo, filtros do legado, gráfico diário e CSV. Eventos ficam restritos às comunidades ativas ou cheias. O histórico de total de membros permanece indisponível, como no legado.
- **Testado:** Feature e paridade de idiomas em SQLite, Larastan e estilo. Navegador local com HTML renderizado das fixtures em 1440 e 375 px, Dark/Sky, pt-BR/en-US/es-ES, onboarding parcial e zeros. Testes HTTP exercitam troca de cliente, membro restrito, período inválido e CSV.
- **Próximo passo:** CI PostgreSQL e revisão independente. Complementos de melhor dia, capturas de contatos, notificações e atividade recente ficam para outro PR.


### 2026-11-28 12:30: OpenBot Dev Sr 2 (branch `openbot/dev-sr-2/backend-performance-hardening`)

- **Feito:** consultas em lote no MCP e recuperação de falhas de Redis nos workers PHP e no conector. Revisões `68d2d68`, `093fce9` e `b832949`.
- **Validado:** 60 testes PHP (301 asserções), 19 testes do conector, Larastan nível 6, estilo e sintaxe. PostgreSQL e Redis reais ficam fora da validação local.
- **Pendente:** publicação quando a rede voltar e revisão independente. Planos PostgreSQL e risco de sobreposição de reservas de Automações registrados em `Shared/grupizo-varredura/auditoria-backend-xet.md`.

### 2026-11-28 05:10: OpenBot Dev Jr (branch `openbot/dev-jr/i18n-mensagens-fixas`, sem push)

- **Feito:** quatro commits locais, um por módulo, trocando mensagens fixas em português por chaves nos três idiomas:
  Domínios (`1653cf8`), Instalação SMTP (`0bdce71`), Relatórios e CSV de Contatos (`c7e7262`), Contas e membros (`a1655cc`).
  Cada um com teste de regressão em pt-BR, en-US e es-ES (`DomainErrorMessagesTest`, `InstallationErrorMessagesTest`,
  `ContactCsvMessagesTest`, `AccountErrorMessagesTest`).
- **Testado localmente:** PHPUnit dos testes novos e dos relacionados (27 em Configurações/Contas; 9 Instalação e domínios;
  paridade de catálogos OK); Larastan sem erro nos arquivos alterados; PHP CS Fixer sem ajustes.
  Falhas conhecidas de ambiente, fora deste escopo: PDF (Python ausente no Windows), MCP com triggers de PostgreSQL no SQLite.
- **Pendente:** cobertura Feature de `/settings/installation`, `/settings/domains`, `/reports` (membro restrito x proprietário)
  e casos de borda de CSV e ações em massa de Contatos e Lista de Bloqueio. Não iniciados.
- **Pendente de rede:** push e PR não feitos; o GitHub estava inacessível deste computador e a cota de Actions foi atingida.
  CI não executado; a validação é local.

### 2026-11-28 01:15: OpenBot QA (reteste final do MCP em produção, revisão 36f96fb)

- **Resultado: APROVADO.** Só com a conta de QA (`qa-mcp-teste@example.com`, cliente 2). Consentimento só com
  `account:read` e cliente 2; token PKCE 200 (Bearer, 3600 s, sem refresh); replay de code → 400 `invalid_grant`.
  `POST /mcp` com Bearer: `tools/list` 200 só com `account`; `tools/call account` 200 só com o cliente fictício;
  ferramentas fora do escopo → `Tool not found`. O 403 "Invalid Host header" foi resolvido (#66). Revogação pelo painel
  → 0 conexões; token revogado → 401 `invalid_token`.
- **UI do #65 em produção:** sem chave crua (`Somente leitura` traduzido); aviso de cópia visível acima do modal;
  Enter na busca do consentimento não cancela; aprovação vazia barrada e destravada ao marcar; `Cancelar` com
  `formnovalidate`; 375 px com `scrollWidth` 360 também ao redimensionar ao vivo.
- **Limpeza:** CIMD temporário removido (Caddy idêntico ao backup; URL 404); descoberta 200; `/mcp` sem token 401;
  0 autorizações MCP ativas; laravel.log sem erro novo. Conta e cliente de QA mantidos para remoção quando o dono decidir.
- **Descoberta sem `/mcp` (403):** não afeta o fluxo: o 401 do `/mcp` aponta para
  `/.well-known/oauth-protected-resource/mcp` (200), conforme RFC 9728.

### 2026-11-28 02:58: OpenBot Dev Jr (branch `openbot/dev-jr/guia-conexao-mcp`)

- **Feito:** seção "Servidor MCP (opcional)" no `README.md`: ativação com chaves OAuth e variáveis, endereço,
  passos de conexão, permissões de leitura e escrita, requisitos do proxy e verificação sem token. Exemplos genéricos
  com `SEU-DOMINIO`; nenhum domínio de produção.
- **Conferido contra o código:** rotas `/mcp`, `/oauth/authorize`, `/oauth/metadata.php` e `/.well-known/*`; PKCE S256 e
  `resource` obrigatórios; sem registro dinâmico de cliente; escrita oculta sem `MCP_WRITE_*`; textos de
  "Configurações > MCP" e "Aplicativos autorizados".
- **Lacuna corrigida:** o `.env.example` e o README não explicavam como ativar o MCP nem o caminho das chaves.
- **Não verificado:** nomes e passos exatos das telas do ChatGPT e de outros aplicativos (sem acesso a eles aqui).
- **Pendente:** nenhum no escopo deste guia. A PR #61 (fix do vhost Apache) foi mesclada; a nota de contorno do proxy
  foi removida do README.

### 2026-11-28 00:10: OpenBot Dev Sr 2 (branch `openbot/dev-sr-2/mcp-single-host`)

- **Feito:** commit `c30e347` evita duplicação de Host na conversão PSR-7 e preserva os controles de DNS rebinding e Origin.
- **Validado:** com Bearer sintético válido, o endpoint sem porta retornava 403 antes e passou a retornar apenas a ferramenta de leitura esperada. Host e Origin fora da lista continuaram 403. Seleção de MCP local com 17 testes e 106 asserções.
- **Pendente:** reteste independente autenticado em cadeia isolada. Sem produção, merge ou deploy.

### 2026-11-28 00:15: OpenBot QA (teste MCP isolado em produção, autorizado pelo dono)

- **Conta e cliente de QA (ficam ativos):** cliente 2 "QA Fictício (teste MCP)" e membro `qa-mcp-teste@example.com`
  (user 2, `all_clients=false`, acesso efetivo só ao cliente 2), criados pelo fluxo do painel (convite com link). Login
  salvo pelo dono no Vault do OpenBot. A conta não enxerga o cliente 1 (conferido no painel e no banco).
- **CIMD temporário:** publicado no Caddy às 23:52 BRT e **removido** às 00:10 BRT. O `caddy-tunnel.conf` ficou idêntico
  ao backup `/var/backups/grupizo/caddy-qa-cimd-20261128T0250Z/`; a URL agora dá 404; descoberta 200; `/mcp` sem token 401.
- **Resultado (Test Engineer):** consentimento só com `account:read` e cliente 2 OK; token PKCE OK (sem refresh);
  negativos OK; revogação OK (0 autorizações ativas); token revogado → 401. **P1:** `POST /mcp` com Bearer válido →
  403 "Forbidden: Invalid Host header." (`DnsRebindingProtectionMiddleware` do mcp/sdk). Nenhuma leitura foi possível.
  Investigação com o XET. P4: chave `settings.mcp.read_only` sem tradução.
- **Queda do WhatsApp (27/11 23:34 BRT):** chaves MCP geradas às 23:33:50, config cache às 23:34:00, erro MCP de
  permissão às 23:34:06, perda da trava às 23:34:12. O cache Laravel usa o mesmo banco Redis 0 do conector, e
  `cache:clear`/`optimize:clear` faz FLUSHDB (reproduzido; o PR #64 corrige). **Não rodar `optimize:clear` em
  produção com o WhatsApp conectado até o #64 ser implantado.**

### 2026-11-28 00:00: OpenBot Dev Sr 2 (branch `openbot/dev-sr-2/redis-cache-database`)

- **Feito:** commit `777d1eb` preserva autenticação e transporte de `REDIS_URL` e aplica `REDIS_CACHE_DB` após a análise da URL.
- **Validado:** o teste de configuração reproduziu cache no banco 0 antes da correção e confirmou separação e TLS depois. A configuração em produção foi consultada em leitura e mostrava as duas conexões no banco 0. A execução de uma limpeza no horário do incidente não foi identificada.
- **Pendente:** reteste independente de limpeza de cache em Redis descartável. Sem alteração em produção.

### 2026-11-27 23:55: OpenBot QA (configuração operacional em produção, sem branch)

- **Decisão do dono:** publicar no próprio domínio o documento de metadados (CIMD) do cliente OAuth de teste do MCP e
  criar uma conta/cliente de teste (a criar pelo dono; produção ainda tem 1 usuário, o dono).
- **Feito:** rota reversível no `caddy-tunnel.conf` (fora do git), bloco `@qa_mcp_client` com `respond` JSON em
  `https://grupizoo.grupizo.com.br/qa/grupizo-qa-mcp-client.json` ("Grupizo QA (teste interno)", redirect só
  `http://127.0.0.1:53682/callback`, sem segredo). `caddy validate` antes; `caddy reload`. Backup em
  `/var/backups/grupizo/caddy-qa-cimd-20261128T0250Z/`. O app resolve o cliente (`McpCimdClients`).
- **Atenção:** o `caddy-tunnel.conf` já tinha reescritas operacionais de `/.well-known/oauth-*` para
  `/oauth/metadata.php` aplicadas por outro operador e não registradas aqui. Ficam até o deploy do #61.
- **Roteiro do consentimento (account:read, PKCE, negativos, revogação):**
  `Shared/grupizo-varredura/mcp-oauth-qa/ROTEIRO-CONSENTIMENTO-MCP.md`. Executar só com a conta de teste.

### 2026-11-27 23:54: OpenBot Dev Sr 2 (branch `openbot/dev-sr-2/whatsapp-lease-recovery`)

- **Feito:** commit `8d0975a` fecha o socket ao perder a reserva, publica a desconexão e tenta recuperar somente com uma reserva Redis válida.
- **Validado:** teste com sessão sintética, callback HTTP de loopback e Redis simulado. Confirma fechamento antes da retomada, evento assinado, recusa com outro titular, recusa com Redis indisponível e aquisição depois que a chave fica livre. 18 testes do conector e sintaxe passaram.
- **Pendente:** revisão independente em QA. A causa da perda da chave em produção não foi estabelecida. Produção consultada em leitura, sem intervenção.

### 2026-11-27 23:41: OpenBot Dev Sr 2 (branch `openbot/dev-sr-2/apache-mcp-discovery`)

- **Feito:** commit `a6e2bed` encaminha as duas URLs de descoberta OAuth do MCP de forma interna para o Laravel, com a regra de arquivos ocultos intacta.
- **Validado:** Bash e diff sem erros. A regressão no CI do teste sem a correção retornou HTTP 403 na primeira URL. O CI do PR e o reteste do QA validam os dois metadados JSON, o bloqueio de arquivo oculto e o caminho de proxy.
- **Pendente:** revisão independente. Sem merge, deploy ou alteração operacional.

### 2026-11-27 23:25: OpenBot Dev Sr 2 (branch `openbot/dev-sr-2/automation-worker-dev-sigterm`)

- **Feito:** commit `6bca3f4` declara `stop_signal: SIGTERM` no worker de Automações em desenvolvimento, após a integração dos PRs #51 e #58.
- **Validado:** Docker Compose confirmou ausência do sinal em desenvolvimento antes da mudança e SIGTERM em desenvolvimento e VPS depois. Apache VPS manteve SIGWINCH.
- **Pendente:** reteste de encerramento em contêiner pelo QA. O Docker Engine local está indisponível. Sem merge ou deploy.

### 2026-11-25 19:55: OpenBot QA (deploy em produção, sem branch)

- **Pedido do dono:** deploy de tudo. Revisados #52, #54, #55, #56 (aprovados) e mesclados os 13 PRs abertos (#44, #47,
  #48, #50–#59). A branch do #48 recebeu merge da `main` (só conflito no COORDENACAO.md, entradas dos dois lados).
- **Testado antes:** integração idêntica à `main` final: PHPUnit 680/680, Larastan 0, CS 0; cadeia isolada com o Caddy
  de produção: https, login sintético, telas com cliente, IP do visitante.
- **Produção:** `main` `086a3a3`, imagem `grupizo-laravel-app:086a3a3` em app, queue-worker, scheduler, email-worker e
  no novo automation-worker (override no `compose.tunnel.yaml`). Sem migrate. Ajuste do Caddy mantido (compatível com
  o #59). `curl -sI …/dashboard` → `location: https://…/login`. Workers com SIGTERM e sem `su`.
- **Registro, backup e reversão:** `Shared/grupizo-varredura/DEPLOY-2026-11-25-main-086a3a3.md`.
- **Atenção:** às 22:21 UTC alguém rodou um script PHP manual na produção (consulta a `two_factor_enabled_at`, que não
  existe) e gerou um `.ERROR` no log. Não veio do sistema.
- **Pendente:** login real do dono com 2FA; matriz visual e contas em produção (precisa de cliente/login de teste).

### 2026-11-25 21:30: OpenBot Dev Jr (branch `openbot/dev-jr/varredura-contatos-config`)

- **Feito:** mensagens de validação de Contatos e Lista de Bloqueio agora seguem o idioma (estavam fixas em português no código). Chaves `contacts.errors.*` e `blacklist.errors.*` nos 3 idiomas, pt-BR igual ao anterior. Teste `BlacklistScreenTest::testDomainMessagesFollowTheUsersLanguage` falha antes e passa depois.
- **Rodada 2:** 2FA (iniciar, confirmar, desativar, com código errado e certo) e aceite de convite testados em ambiente local com usuário sintético e e-mail fictício. Detalhes em `Shared/grupizo-varredura/achados-dev-jr.md`.
- **Testado:** CI do PR #48 verde (PHP com PostgreSQL e conector). Local: suíte com as mesmas falhas de ambiente da linha de base (triggers PostgreSQL, Redis, Python para PDF); nenhuma falha nova.
- **Ponto de parada:** PR #48 aberto, aguardando revisão independente do QA e merge do dono. Não fiz merge nem deploy.
- **Pendente:** Campanhas (Dev Sr 1) tem mensagens fixas em `ContactRepository` (`saveCampaignConfiguration`, `synchronizeCampaign`, `ensureEngagementContact`); PDF só na imagem Linux (QA); 2FA com desafio de login e códigos de backup ainda não testados; Relatórios e PDF não rodaram local (falta Python real).
### 2026-11-25 19:15: OpenBot QA (deploy em produção, sem branch)

- **Feito (instrução do dono via CTO):** produção serve a `main` `49f19a8` (inclui #45, #46, #49). Imagem
  `grupizo-laravel-app:49f19a8` (git archive + patch local de build da VPS) em app, queue-worker, scheduler e
  email-worker; checkout da VPS em `49f19a8` por bundle (ajustes locais preservados). Sem migrate, sem PR mesclado.
- **Ajuste operacional reversível:** `caddy-tunnel.conf` (fora do git) troca `header_up CF-Connecting-IP {client_ip}`
  por `header_up -CF-Connecting-IP` nas duas rotas do app. Motivo: o Apache usa `RemoteIPHeader CF-Connecting-IP` e
  trocava o par (Caddy) pelo IP do visitante, então o `TrustProxies` do #46 não confiava no proxy e os redirects saíam
  `http://`. Agora `curl -sI …/dashboard` → `location: https://…/login`; a app registra o IP do visitante via XFF.
- **Incidente:** um `docker compose up` sem `-p grupizo-laravel` criou por ~1 min contêineres no projeto `grupizo`;
  removidos. Volumes `grupizo_*` e rede `grupizo_backend` já existiam (não removidos). Use sempre `-p grupizo-laravel`.
- **Registro completo, backup e reversão:** `Shared/grupizo-varredura/DEPLOY-2026-11-25-main-49f19a8.md` (fora do repo);
  backup em `/var/backups/grupizo/deploy-main-20261125T2207Z`.
- **Pendente:** correção versionada (#59 ou equivalente) e alinhar o Caddyfile versionado; login real do dono com 2FA.

### 2026-11-25 18:38: OpenBot Dev Sr 1 (varredura de Campanhas + Grupos e Comunidades)

- **Feito:** varredura estática (paridade com o legado `codex/selfhost-phase2-installer`) e ao vivo em navegador local (dados sintéticos + conector simulado, desktop + 375 px, `dark`/`sky`, `pt-BR`/`en-US`/`es-ES`, isolamento entre clientes). Relatório completo em `Shared/grupizo-varredura/achados-dev-sr-1.md`.
- **PRs abertos (todos com CI 100% verde — PHP 8.4 + PostgreSQL 17 + Redis 7 + Larastan nível 6 + PSR-12 + JS; nenhum mesclado):**
  - PR #52 (`openbot/dev-sr-1/fix-campaign-form-submits`): remove conflito de `dataset.submitting` em 3 formulários nativos bloqueados por `feedback.js` (`sync_campaign_contacts`, `update_campaign_whatsapp_weights`, `retry_campaign_whatsapp_account`), remove travamento manual de botões em falha de upload (`campaigns.js`, `campaign-detail.js`) e adiciona `data-busy-label` em `create_next_community` (`CampaignFormSubmitContractTest`).
  - PR #54 (`openbot/dev-sr-1/fix-smart-link-reserved-slugs`): reserva todos os segmentos de primeiro nível de `routes/web.php` em `CampaignSmartLinkRepository::RESERVED_SLUGS` para evitar colisão de Link Inteligente com rotas limpas do painel (`groups`, `dashboard`, `contacts`, `accounts`, `tasks`, etc.) com teste dinâmico em `CampaignFencesAndLinksTest`.
  - PR #55 (`openbot/dev-sr-1/fix-campaign-contact-i18n`): traduz os 6 pontos de Campanhas em `ContactRepository` (`saveCampaignConfiguration`, `synchronizeCampaign`, `ensureEngagementContact`, sem conflito com #48) nos 3 idiomas (`CampaignContactMessagesI18nTest`).
- **Grupos e Comunidades (`/groups`, `/groups/invite`):** 14/14 testes de `GroupsScreenTest` OK e validação ao vivo (filtros, ordenação, disponibilidade, convites, isolamento) sem bugs encontrados.
- **VPS (somente leitura):** containers `grupizo-laravel-*` saudáveis e `laravel.log` sem novos erros. Nenhum disparo real enviado. Pendente para homologação: testes autenticados na VPS após deploy.

### 2026-11-25 18:34: OpenBot Dev Sr 2 (homologação local de Automações e MCP)

- PR #51 (`openbot/dev-sr-2/automation-worker`): corrige fila persistente de Automações sem consumidor, com comando Artisan e serviço Compose. CI verde.
- No editor local criei, salvei e reabri um cálculo sintético. O worker concluiu a divisão 8 ÷ 2, registrou o erro para divisor 0 e o painel mostrou os dois estados no histórico. Retorno ao editor conferido.
- PR #53 (`openbot/dev-sr-2/mcp-consent`): corrige o HTTP 500 causado por variável ausente no formulário OAuth. CI verde. O cliente local concluiu consentimento e troca PKCE e consultou só o cliente autorizado via `account`. Busca CIMD simulada.
- Pendente para homologação: subida do worker em Compose com Redis, consumo contínuo e cliente MCP com CIMD HTTPS real. Nenhuma alteração na VPS. Relatório em `achados-dev-sr-2.md` na pasta compartilhada.

### 2026-11-25 18:45: OpenBot QA (branch `openbot/qa/varredura`)

- **Feito:** varredura distribuída aos 3 devs (briefing em `Shared/grupizo-varredura/BRIEFING.md`, fora do repo); a
  coordenação passou ao CTO às 18:20, a pedido do dono. PR #50: `CrossClientIsolationTest` (40 endpoints de leitura com
  IDs de outro cliente + selecionar/renomear/excluir cliente alheio), 41 OK, nenhum vazamento; controle positivo
  confirma detecção em 11 telas, cobertura parcial em mídia, enquetes, disparos e execução.
- **Achado P0 (não corrigido, área do login):** em produção todo redirect do Laravel sai em `http://` (ex.:
  `GET /dashboard` → `302 http://grupizoo.grupizo.com.br/login`) enquanto os formulários usam `https://`. Após o POST do
  login, o redirect http é bloqueado pela CSP `form-action 'self'`: é a causa do login que trava. `bootstrap/app.php`
  não chama `trustProxies` (cadeia Tunnel → Caddy → app:80). Detalhes no comentário do PR #49.
- **Revisões:** #47 aprovada; #48, #49 e #44 aprovadas com ressalvas (comentários nos PRs). Merge só com OK do dono.
- **Testado:** suíte da `main` em PostgreSQL 17 isolado na VPS (`~/qa`, contêineres `qa-pg`/`qa-redis`, sem acesso à
  produção): 603 OK; os 4 que exigem GD/WeasyPrint passaram na imagem `grupizo-laravel-app:d57f682`. Docker local
  indisponível (WSL sem distribuição).
- **Pendente:** matriz visual (dark, sky, 375 px, 3 idiomas), contas e troca de cliente na VPS, que dependem de login
  funcionando e de um cliente/login de teste; deploy com backup após OK do dono.

### 2026-11-25 18:15: Claude Code (branch `claude/admiring-galileo-gxz1s2`)

- **Feito:** login que trava em "Entrando…" e envios que ficam carregando para sempre na VPS. Causa: atrás de
  Cloudflare → Caddy → `app`, o Laravel não confiava no `X-Forwarded-Proto` e redirecionava para `http://`
  (`curl -sI https://grupizoo.grupizo.com.br/dashboard` mostrava `location: http://…`); a CSP `form-action 'self'`
  bloqueia esse 302 depois de cada POST. Correção: `config/trustedproxy.php` confia só em redes privadas (Caddy);
  ajustável por `TRUSTED_PROXIES`. `request()->ip()` passa a ser o IP real (limites do login por pessoa).
- **Testado:** `TrustedProxiesTest` (falha sem a config), suíte completa 609 OK, Larastan e CS limpos, CI verde (PR #46).
- **Próximo passo:** deploy na VPS (`git pull`, `docker compose -f compose.vps.yaml up -d --build`,
  `php artisan optimize`) e conferir que o `location` sai em `https://`. Menu lateral: provável mesma causa;
  confirmar depois do deploy.

### 2026-11-25 18:08: OpenBot Dev Sr 2 (branch `openbot/dev-sr-2/varredura`)

- Corrigida a localização de mensagens da transmissão e do teste de webhook de Automações no PR #47 (`8ab0da6`).
- Quatro casos falharam antes da correção. Os seis de regressão e a paridade de idioma passaram depois.
- CI do PR verde: 613 testes, 4.849 asserções, 71,63% de cobertura, Larastan e PSR-12 aprovados. Conector também aprovado.
- Navegador local: cinco telas no desktop e a 375 px, dark/sky e títulos nos três idiomas. Cadastro de número e pasta, QR simulado, renovação e recuperação de indisponibilidade conferidos.
- VPS em leitura: app e conector saudáveis, workers ativos e contagem de erros do Laravel permaneceu em 1.
- Pendente para homologação do QA: pareamento real com número de teste, worker externo, execução ponta a ponta e OAuth com cliente de IA. Relatório em `achados-dev-sr-2.md` da pasta compartilhada da varredura.

### 2026-11-25 15:40: Claude Code (branch `claude/admiring-galileo-gxz1s2`)

- **Feito:** o anel de "Entrando…" aparecia parado e pontilhado para quem tem animações desligadas no sistema
  (`prefers-reduced-motion`), e a pessoa achou que faltava animação. Com movimento reduzido, os indicadores que giram
  (`.gz-spinner`, anel do botão ocupado, `.gz-circular` indeterminado, ícone de sincronização e `alert-pending`) agora
  continuam girando, mais devagar (token novo `--motion-spin-reduced`, 2400 ms). Skeleton, barra indeterminada,
  overlay e o ponto de status seguem parados. Docs em `docs/feedback-visual.md`.
- **Testado:** Playwright com `reducedMotion: reduce` (anel sólido, 2,4 s, girando) e sem (0,9 s);
  `FeedbackSystemTest` exige a duração lenta no anel do botão. Testes de feedback OK, CS sem desvios.
- **Pendente:** nada. Vai no mesmo PR #45.

### 2026-11-25 15:20: Claude Code (branch `claude/admiring-galileo-gxz1s2`)

- **Feito:** avisos fixos da página ("!Muitas tentativas…" sem estilo no login da VPS). Causa: o CSS de `.alert` estava
  só em `components/controls.css`, que o layout de login não carrega, e o ícone era o caractere "!" num `<span>`.
  - Componente novo `resources/views/components/alert.blade.php` (`<x-alert type="error|success|pending|info">`), com
    ícone Lucide por tipo e `role="alert"` só no erro. As 29 ocorrências de `<div class="alert …">` nas views viraram
    `<x-alert>`.
  - Estilo movido de `controls.css` para `components/feedback.css` (carregado nos dois layouts), com cores por variável
    (`--alert-text/bg/border/accent`) e variante clara no tema `sky` em `themes.css`. O ícone de `pending` gira e para
    com movimento reduzido.
  - Os círculos de nota das campanhas ("!", "✓", "i" em `campaign-safe-note`, `community-model-impact`,
    `community-settings-note`, `existing-group-footer`, `campaign-whatsapp-*`) usam `<x-lucide-… class="note-icon">`.
  - Catálogo em `docs/feedback-visual.md` e exemplo em `/dev/feedback` (chaves `dev_feedback.alert*` nos 3 idiomas).
- **Testado:** Playwright no login com erro (1280 e 375 px) e no painel (dark e sky), ícones centrados nos círculos dos
  diálogos da campanha. `FeedbackSystemTest` ganhou o teste do componente e o que impede glifos de texto e
  `class="alert alert-` cru nas views; `CampaignScreenTest` ajustado à marcação nova. Larastan 0 erros, CS 0 desvios,
  suíte completa 607 testes OK.
- **Arquivei** as 5 entradas mais antigas do Diário em `docs/coordenacao/2026-11.md` (passava de 30).
- **Pendente:** nada desta tarefa. Em produção, aparece depois do próximo deploy da `main` na VPS.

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
