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

### 2026-12-03 — OpenBot Dev Sr 2 — Integração da madrugada

- **Integração:** retirada do e-mail e recuperação sem SMTP, modal de comunidade e notificações, storage compartilhado do conector e PR #89 sobre ab72e04.
- **Correções:** rejeição pré-reserva identificável, reconciliação conservadora e auditada, timeout do PDF independente de pipes e atualização corretiva de ws.
- **Validação e corte:** ver relatório compartilhado 2026-12-03-backend-release.md. A branch é local. Deploy, conciliação histórica e WhatsApp real permanecem com o CTO.

### 2026-12-03 00:55 — OpenBot Dev Sr 2 — Retirada do envio de e-mail

- **Feito:** a branch `openbot/dev-sr-2/sem-email-backend` reúne a recuperação local sobre `ab72e04`,
  a retirada dos transportes/filas SMTP e a interface de `81ad575`. Permanecem os registros históricos,
  convites por link e três fluxos de recuperação. O worker externo aceita apenas egress HTTP e eventos
  do Google Calendar são criados sem convidados e lembretes.
- **Verificado:** 44 testes direcionados passaram em PostgreSQL 17, incluindo as rotas antigas, autorização,
  os três fluxos de recuperação, a interface em três idiomas e a fila legada. Upgrade de `ab72e04`
  preservou configurações, três estados de fila e um modelo personalizado. Larastan e estilo passaram.
  Os dois Compose resolvem sem serviços de envio mesmo com o perfil e a flag antigos.
- **Ponto de parada:** diff local para revisão do CTO e QA. O procedimento de corte e reversão está em
  `docs/plano-de-migracao.md`. O daemon Docker local está parado.

### 2026-12-02 21:07 — OpenBot CTO — Recuperação de senha sem SMTP

- **Feito:** recuperação com código do autenticador e código salvo, comando Artisan para emitir links de uso único e delegação à conta principal limitada a convidados ativos da própria organização. Links delegados expiram em 15 minutos e a redefinição invalida as sessões anteriores.
- **Verificado:** 25 testes de autenticação, convites, isolamento e rotas passaram no SQLite. A migração foi aplicada, revertida e reaplicada. A comparação da suíte completa com a base local reproduziu as mesmas 49 falhas em ambos os lados. Revisão independente confirmou os ajustes na ordem dos bloqueios e na compatibilidade de reversão.
- **Ponto de parada:** alterações locais na branch `codex/recuperacao-sem-smtp`. Falta rodar a suíte e a cobertura do CI com PostgreSQL e Redis antes do commit e da publicação. Nenhum deploy foi iniciado.

### 2026-11-29 03:05: OpenBot Dev Sr 1 (branch `openbot/dev-sr-1/invite-email-rate-limit`)

- **Feito:** adicionado limite de taxa exclusivo para enfileiramento de e-mails de convite/reenvio de equipe (`TeamInvitationEmailRateLimiter` + `TeamInvitationEmail` + `TeamSettingsController`), com contagem compartilhada entre convite e reenvio em dois baldes atômicos (`auth_throttles` com `lockForUpdate()` em ordem fixa organização → destinatário): padrão conservador de 3 e-mails/hora por `(organização, destinatário normalizado)` e 20 e-mails/hora por organização (`config/grupizo.php`). Identidades usam HMAC-SHA256 com `appKey()` sem PII em chaves ou logs. Quando o e-mail está desabilitado/indisponível o limite não interfere; no reenvio limitado o token anterior não é rotacionado/invalidado e o usuário recebe feedback claro nos 3 idiomas (`pt-BR`, `en-US`, `es-ES`); na criação limitada o link copiável continua disponível com aviso claro.
- **Testado:** `TeamInvitationRateLimitTest` cobrindo limites padrão, contagem compartilhada convite/reenvio sem invalidar link anterior, normalização de maiúsculas/espaços, ausência de PII em banco e logs, isolamento entre organizações e limite organizacional, SMTP desabilitado/indisponível, permissões, recuperação de senha intocada, 3 idiomas e serialização `FOR UPDATE` em PostgreSQL com duas conexões.
- **Próximo passo:** CI completo no GitHub Actions e revisão independente de QA; sem VPS, DNS, envio real ou merge.

### 2026-11-29: OpenBot Dev Sr 2 (branch `openbot/dev-sr-2/outbound-dkim`)

- **Feito:** piloto SMTP com OpenDKIM em rede privada, chave RSA persistente e seletor explícito. O Postfix devolve erro temporário se o assinador estiver indisponível e exige TLS 1.2 ou superior na saída. O spool assinado usa volume próprio. Corrigida a troca de SMTP externo autenticado para relay interno na tela de Instalação (P1 do QA, commit `3df3670`).
- **Testado localmente:** regressão HTTP da troca de SMTP, paridade de idiomas, Larastan, PSR-12, configuração dos dois Compose e sintaxe dos scripts. O CI executa Postfix/OpenDKIM com capturador em rede isolada.
- **Próximo passo:** CI e revisão independente. O piloto real depende de publicação e conferência de DNS, saída TCP 25 e caixas de teste autorizadas.

### 2026-11-29: OpenBot Dev Sr 2 (branch `openbot/dev-sr-2/outbound-mail`)

- **Feito:** perfil Docker opcional de Postfix SMTP de saída com spool privado e rede de submissão limitada ao app/worker. SMTP externo e fila Laravel preservados. Convites novos ou renovados usam o modelo criptografado quando há SMTP habilitado e mantêm o link copiável.
- **Testado:** filas e links de recuperação/convites, autorização, aceitação SMTP e classificação de falhas, com capturador isolado. Compose local/VPS renderizado. CI executa Postfix com clientes permitidos e recusados, reinício, persistência do spool e entrega em rede sem saída pública.
- **Piloto:** ainda requer domínio, PTR/SPF, DKIM, DMARC, porta de saída e caixas controladas. README documenta a ativação explícita. Nenhum envio real, DNS, VPS ou merge nesta entrega.

### 2026-11-29 02:32: OpenBot Dev Sr 1 (branch `openbot/dev-sr-2/dashboard-operational`)

- **Feito:** resolvido o conflito de merge do PR #80 com a `main` (`788ae3a`) em `COORDENACAO.md`, preservando integralmente as entradas posteriores da `main` (#81–#85) e o painel operacional do Dashboard após onboarding 3/3.
- **Revisado:** escopo, consultas (`DashboardOverview` / `DashboardPeriod`), isolamento pelo cliente ativo da sessão e `effective_client_access`, filtros/exportação CSV e `node --check` em `dashboard.js`.
- **Próximo passo:** CI completo no GitHub Actions (PostgreSQL 17, Larastan, PSR-12, PHPUnit + cobertura e scripts) e revisão independente de QA no head final, sem merge nem VPS.


### 2026-11-28: OpenBot Dev Sr 2 (branch `openbot/dev-sr-2/docker-mcp-default`)

- **Feito:** MCP de leitura por padrão nos dois Compose. O entrypoint web gera o material OAuth como www-data sob trava de arquivo e publica o conjunto por renomeação. A pasta privada fica fora da preparação do volume compartilhado. Configuração explícita completa prevalece; configuração parcial ou inválida é preservada e impede o startup com MCP ativo.
- **Testado:** inicialização e reinicialização, opt-out, material explícito, preservação em falhas, discovery, consentimento, PKCE e listagem de leitura com fixture local. A configuração dos dois Compose foi resolvida localmente; CI exercita a inicialização concorrente no Docker.
- **Limite:** Docker daemon indisponível localmente. Nenhum deploy, alteração em VPS, worker MCP ou flag de escrita.


### 2026-11-28: OpenBot Dev Sr 2 (branch `openbot/dev-sr-2/panel-community-worker`)

- **Feito:** `grupizo:panel-community-worker` consome modelos, configuração e provisionamento originados no painel. Os produtores do painel e do Link Inteligente sinalizam `panel-community`; os produtores MCP mantêm `mcp-write`. O worker repesca reservas do painel no PostgreSQL mesmo sem o sinal. O dispatcher confere novamente a origem antes de chamar os protocolos existentes.
- **Testado:** Artisan `--once` com conector simulado e Redis desativado, recuperação por recibo, operações MCP preservadas e isolamento de falha. Configuração efetiva dos dois Compose passou. PostgreSQL 17 é coberto pelo CI.
- **Implantação futura:** no projeto que usa `compose.vps.yaml` e `compose.tunnel.yaml`, aponte também `services.panel-community-worker.image` no override para a imagem Laravel da revisão aprovada. Este trabalho não ativou serviços, executou migrações ou drenou operações em produção.


### 2026-11-28: OpenBot Dev Sr 2 (branch `openbot/dev-sr-2/campaign-local-model`)

- **Feito:** o painel conclui na transação de reserva o modelo sem alvo, trabalho anterior ou autorização MCP. O protocolo reaplica a mesma reserva local interrompida e registra a auditoria uma vez. O caminho de transporte continua no worker legado.
- **Testado:** Feature do primeiro modelo, repetição e preservação da operação externa com conector simulado. CI PostgreSQL cobre falha ao gravar o recibo e trava concorrente em outra conexão.
- **Limite:** transições externas, configuração de Comunidades na fila, provisionamento em segundo plano e ações de escrita MCP continuam a exigir uma decisão sobre o consumidor. Nenhum serviço novo ou varredura de operações pendentes.


### 2026-11-28 20:25: Claude Code (branch `claude/admiring-galileo-gxz1s2`)

- **Feito:** o engajamento da campanha saiu da janela e virou a página `/campaign/engagement?campaign={id}`
  (rota `campaigns.engagement-page`, método `CampaignController@engagement`, view `campaigns/engagement.blade.php`).
  O cartão "Engajamento" da campanha virou link; o caminho de volta é Campanhas › campanha › Engajamento.
  O JS saiu de `campaign-detail.js` para `public/assets/js/campaign-engagement.js`, com Comunidade, classificação
  e página no endereço (`history.replaceState`). Endpoints de lista, tag e exportação não mudaram. CSS que era
  preso a `dialog.campaign-engagement-dialog` passou para `.campaign-engagement-page`; o partial da janela foi apagado.
- **Testado:** `CampaignEngagementPageTest` (visitante, dono, outro cliente, id inválido) e asserção do link em
  `CampaignScreenTest`; suíte completa 740 testes passando; Larastan e PHP CS Fixer sem erros. Playwright local:
  link abre a página, filtro fica no endereço após recarregar, erro 500 mostra "Não foi possível carregar o
  engajamento.", tela de 375px sem rolagem lateral.
- **Commits:** `d44d192` na branch acima. **Pendente:** PR e merge, quando a pessoa pedir.
- **Diário:** 18 entradas mais antigas movidas para `docs/coordenacao/2026-11.md`.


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

