# Auditoria de arquitetura — 2026-11-25

Autor: Claude Code (branch `claude/busy-hamilton-xjna5f`). Diagnóstico apenas: nenhum arquivo de código foi alterado.
O plano da seção 5 espera aprovação da pessoa.

## 1. Como foi feito

| Ferramenta | Situação | Uso |
|---|---|---|
| jscpd (skills `codebase-refactoring`, `dry-refactoring`) | Rodou | Duplicação em `app`, `resources/views`, `public/assets/js`, `public/assets/css`, `tests`; complexidade e saúde |
| Larastan nível 6 | Rodou no CI (execução 257, `053c11c`): passou | Esta sessão na nuvem não baixa pacotes do GitHub, então não rodou localmente |
| Laravel Boost | Não instalado | `boost:install` depende do mesmo download bloqueado |
| Skills "Software Architecture" e "Superpowers" | Não disponíveis nesta sessão | Substituídas por análise própria |
| Scripts próprios (tokenizer do PHP, grafo de dependências) | Rodaram | Tamanho de métodos, N+1, ciclos, código morto, cobertura por rota |

Números de partida: 316 arquivos PHP em `app/` (59.750 linhas), 54 controllers, 8 FormRequests, 0 Policies, 1 Model
(`User`), 1 Enum, 0 Jobs, 0 Events/Listeners, 118 rotas, 526 testes. Saúde jscpd de `app/`: **43 (D)** —
duplicação 46, complexidade 41.

### O que a arquitetura atual tem de bom (e deve ser preservado)

- Domínio separado por área em `app/Domain/<Área>`, controllers sem SQL (só 5 usam `DB::`, todos triviais).
- Isolamento entre clientes centralizado na view `effective_client_access`; métodos `...ForUser`/`...Owned` sempre
  filtram por ela. Nenhuma rota sem teste por URI ou nome, salvo 3 (seção 3.14).
- SQL sempre parametrizado. Os 6 pontos que montam nomes de coluna/tabela usam só constantes do servidor.
- Ledgers, travas `FOR UPDATE`, idempotência e barreiras portados do original com testes.
- Padrão bom já existente: a tela de campanha usa `Campaigns/Panel/*Actions` (uma classe por grupo de ações,
  `CampaignPanelInput` de entrada, `CampaignActionResult` de saída). É a base proposta para as outras telas.
- Front-end com pouca duplicação: views 2,8%, JS 1,6%, CSS 2,1%.

## 2. Resumo por gravidade

| # | Problema | Gravidade | Risco se ficar como está |
|---|---|---|---|
| 3.1 | Fluxos assíncronos sem quem os execute (automações, aprovações do MCP, workflows) | **Crítica** | Funções que parecem prontas não rodam em produção |
| 3.2 | 61 testes fora do Larastan | Alta | Viola a regra "sem exceção"; erros de tipo nos testes passam |
| 3.3 | Service locator: 877 `app(X::class)` e 64 classes com métodos estáticos | Alta | Dependências escondidas, difícil testar e substituir |
| 3.4 | Arquivos e métodos gigantes | Alta | Mudanças arriscadas, revisão difícil |
| 3.5 | Duplicação no MCP, conector e repositórios (9,86%) | Alta | Correção num lugar e não no outro |
| 3.6 | Controllers de Configurações com regra de negócio e sem FormRequest | Média | Regras de segurança (senha, 2FA, equipe) espalhadas em controllers |
| 3.7 | Validações repetidas e regras divergentes entre painel e MCP | Média | Mesma entrada aceita num canal e recusada no outro |
| 3.8 | Status e listas como strings soltas (sem Enum) | Média | Erro de digitação vira bug silencioso |
| 3.9 | Contexto da conta recalculado em views (consultas repetidas por página) | Média | Consultas extras em toda página do painel |
| 3.10 | Ciclos de dependência entre áreas | Média | Acoplamento: mexer no conector afeta Campanhas e MCP |
| 3.11 | Predicado de acesso copiado 150 vezes | Média | Uma cópia esquecida = vazamento entre clientes |
| 3.12 | Código morto e código sem uso | Média | Manutenção de código que não roda |
| 3.13 | Segurança: logs com mensagem de exceção, regex sem `D`, falhas engolidas sem log | Baixa/Média | Dados pessoais em log; falhas invisíveis |
| 3.14 | Lacunas de teste | Média | Regressões nas ferramentas do MCP e nos controllers grandes |
| 3.15 | Mensagens de domínio fixas em português | Baixa | Usuário em inglês/espanhol recebe erro em português |
| 3.16 | Componentes de interface repetidos | Baixa | Pequenas divergências visuais |

## 3. Diagnóstico

### 3.1 Fluxos assíncronos sem executor — Crítica

O código grava operações para "depois", mas nada as processa:

- **Automações:** `Domain/Automations/AutomationEngine.php` (1.797 linhas) não é chamado por nenhuma classe, rota ou
  comando; só pelos testes. Gatilhos `trigger.schedule` (cron) também não têm quem os dispare.
- **Aprovações do MCP:** `McpApprovedExecution::queue()` grava a execução aprovada; `pending()`/`processOne()` existem,
  mas nenhum comando os chama. Com `MCP_AUTO_EXECUTE_APPROVALS_ENABLED` ligado, a aprovação fica em `queued`.
- **Workflows:** 21 métodos `processOne` (19 em `Domain/Mcp`, mais `CampaignGroupProvisionWorkflow` e
  `CampaignCommunityConfigurationWorkflow`); só 1 é chamado fora dos testes.
- **Domínios personalizados:** `DomainsSettingsController` comenta que "as checagens ficam agendadas no PostgreSQL",
  mas não há worker de domínio.
- **Agendador e fila:** `compose.vps.yaml` sobe `queue-worker` e `scheduler`, mas não há Jobs nem tarefas agendadas
  (`routes/console.php` só tem `inspire`). `grupizo:prune-audit-logs` existe e não está agendado.

O `docs/plano-de-migracao.md` prevê "worker de escrita do MCP", "worker de domínio" e workers como comandos `artisan`.
**Antes de corrigir, é preciso confirmar no repositório original** como cada fluxo roda lá (`bin/*.php`, cron) e
portar igual.

### 3.2 Exceções no Larastan — Alta

`phpstan.neon` exclui 61 arquivos de teste (`excludePaths`), justificando closures com `use (&$x)`. O `AGENTS.md`
proíbe "adicionar exceção para fazer o CI passar". O código de `app/` também usa `array<mixed>` 594 vezes, contra
265 formatos `array{...}`: o nível 6 passa, mas checa pouco o formato das linhas que vêm do banco.

### 3.3 Service locator e métodos estáticos — Alta (SOLID: inversão de dependência)

- 877 chamadas `app(Classe::class)` no meio do código: Mcp 541, Campaigns 184, Automations 142. Maiores:
  `AutomationEngine` 67, `McpWriteTools` 58, `McpReadTools` 40, `McpScheduleCreation` 37.
- 64 classes com `public static function`. As ferramentas do MCP misturam estado estático (`self::row`,
  `self::result`, `LegacyDb::connection()`) com instância.
- 69 arquivos usam `LegacyDb` (PDO direto). Isso é intencional (travas finas portadas) e **não** deve virar
  Eloquent; o problema é a chamada estática, não o PDO.
- Efeito colateral: construtores parecem pequenos (o maior tem 9 parâmetros) porque as dependências estão escondidas.

### 3.4 Arquivos e métodos grandes — Alta

| Arquivo | Linhas | Métodos | Maior método |
|---|---|---|---|
| `Domain/Campaigns/CampaignRepository.php` | 3.745 | 109 | `reserveNextCommunity` (140) |
| `Domain/Automations/AutomationEngine.php` | 1.797 | 50 | `executeNode` (**530**) |
| `Domain/WhatsApp/WhatsAppConnector.php` | 1.278 | 67 | `request` (61) |
| `Domain/Automations/AutomationRepository.php` | 1.085 | 36 | `queueNodeTest` (125) |
| `Domain/Contacts/ContactRepository.php` | 1.071 | 41 | `synchronizeCampaign` (75) |
| `Domain/Campaigns/CampaignWhatsAppAccountRepository.php` | 1.027 | 29 | `assignBroadcastTargets` (155) |
| `Domain/Accounts/AccountService.php` | 936 | 27 | `ensureForUser` (77) |
| `Domain/Campaigns/CampaignCommunityConfigurationWorkflow.php` | 899 | 30 | `processOne` (137) |
| `Domain/Mcp/McpScheduleCreation.php` | 856 | 25 | `advance` (147) |
| `Domain/Reports/ReportService.php` | 816 | 24 | `coreMetrics` (108) |

Outros métodos acima de 100 linhas: `McpServerFactory::handle` (**414**), `McpScopes::available` (183),
`SecuritySettingsController::update` (159), `AutomationWorkflow::normalize` (151), `AutomationHttpClient::request`
(130), `AutomationEventBus::publish` (116), `TeamSettingsController::update` (112) e mais 12 entre 100 e 140.

Controllers maiores: `NumbersController` (483), `GroupsController` (372), `AutomationApiController` (368),
`AutomationsController` (332), `CampaignController` (276).

### 3.5 Duplicação — Alta (DRY)

jscpd em `app/`: 701 clones, 5.887 linhas (9,86%).

| Linhas | Onde | Natureza |
|---|---|---|
| 264 | dentro de `WhatsAppConnector.php` | blocos de chamada HTTP ao conector repetidos por operação |
| 196 | dentro de `CampaignRepository.php` | consultas de campanha com o mesmo filtro de acesso |
| 170 | `McpScheduleEditTools` × `McpScheduleRouteTools` | mesmo protocolo de aprovação/despacho/reconciliação |
| 161 | dentro de `McpWriteTools.php` | validação e resposta repetidas por ferramenta |
| 134 | `McpCampaignBroadcastTools` × `McpPollSendTools` | mesmo fluxo de envio aprovado |
| 125 | `McpCommunityTextSendTools` × `McpDirectMessageTools` | idem |
| 101 / 92 | `McpScheduleCreation` × Broadcast/Poll | idem |
| 99 | `McpCampaignNumberAdditionTools` × `McpCommunityProvisionTools` | idem |
| 85 | dentro de `AutomationEngine.php` | ramos de nó parecidos |

Métodos privados repetidos idênticos ou quase: `byApproval()` (12 classes do MCP), `result()` (19), `userId()`
(16 controllers), `json()` (9), `pdo()` (9), `supportsForUpdate()` (5, sendo que `LegacyDb::supportsForUpdate()` já
existe).

Testes: 19,2% duplicados (ex.: 457 linhas entre `McpBroadcastContentTest` e `McpCampaignBroadcastSendTest`).

Serviços sobrepostos: `Groups/CommunityCreationService` e `Groups/CommunityImportService` repetem
`Campaigns/CampaignCommunityCreationService` e `CampaignCommunityImportService`, e os de `Groups` não são usados.
`Http/Support/Psr7Bridge` substituiu `McpHttp::request()`/`send()`, que ficaram sem uso.

### 3.6 Controllers com regra de negócio — Média

- `SecuritySettingsController::update` (159 linhas, 9 serviços injetados): troca de senha, 2FA, sessões e tokens num
  `if` por ação, com validação inline.
- `TeamSettingsController::update` (112), `AccountSettingsController::update` (93), `CompanySettingsController`,
  `ClientContextController::update` (79), `LoginController::store` (83), `TwoFactorLoginController::store` (89).
- Nenhuma tela de Configurações tem FormRequest.
- Telas com FormRequest (`*ActionRequest`) têm `rules()` vazio e validam em métodos `...Problem()` (para manter as
  mensagens e a ordem do original). É aceitável, mas `nameProblem`/`phoneProblem` estão copiados entre
  `AccountActionRequest` e `NumberActionRequest`.
- `NumbersController`, `GroupsController`, `ContactsController` e `AutomationsController` usam `match` sobre `action`
  com a lógica no próprio controller, ao contrário de `CampaignController`, que delega a `Panel/*Actions`.

### 3.7 Validações duplicadas e divergentes — Média

- Regex de identificador copiado: `/^[a-f0-9]{48}$/D` 21×, `{32}` 18×, `{64}` 17×, e versões sem `D` (aceitam `\n`
  no fim) 17×.
- Limites copiados: `mb_strlen($name) > 120` 15×, `< 2` 12×, `$message > 4000` 8×, `$description > 1000` 6×.
- `FILTER_VALIDATE_INT` com `min_range 1`: 55×.
- Período de relatório: lista de presets repetida em `McpWriteTools`, `McpServerFactory` e `ReportService`; título
  validado (3 a 160) só no MCP.

### 3.8 Valores fixos e falta de Enums — Média

- Status como string: `'completed'` 141×, `'queued'` 113×, `'failed'` 107×, `'uncertain'` 103×, `'dispatching'` 93×,
  `'pending'` 86×, `'rejected'` 73×. Existe 1 Enum no projeto.
- URLs de serviços externos (Google, Cloudflare, reCAPTCHA/Turnstile, Pwned Passwords, claude.ai) no código. São
  constantes de protocolo e podem ficar, mas devem estar em constantes nomeadas ou em `config/services.php`.
- `McpHttp::request()` lê `$_SERVER` (sem uso hoje, ver 3.12). `env()` fora de `config/`: nenhum. Configuração via
  `LegacyConfig` → `config('grupizo.legacy_env')`, que está correto.

### 3.9 Consultas repetidas e N+1 — Média

- `components/sidebar.blade.php` e `components/settings-nav.blade.php` chamam `AccountService::ensureForUser()`,
  `ClientService::allForUser()`, `ClientContext::current()`, `InstallationAdministration::isAdministrator()` e
  `AccountService::profile()` direto no Blade. O middleware `EnforceActiveSession` já calcula o contexto e o guarda
  em `account_context`, mas as views recalculam: consultas repetidas em toda página.
- Laços com consulta dentro: 25 encontrados. A maioria percorre listas fixas e pequenas (tabelas de um ledger) ou
  trava linha por linha de propósito. Os que valem revisar: `McpContactSyncTools:259` (9 consultas por comunidade,
  em lotes de 5), `CampaignCommunityConfigurationWorkflow:529`, `CampaignModelWorkflow:235`,
  `CustomDomainRepository:414`.
- Sem Eloquent, não há N+1 clássico de relacionamento; o risco está nas chamadas a repositório dentro de laços.

### 3.10 Dependências circulares — Média

- Entre áreas: `Campaigns ↔ WhatsApp` (27/4), `Mcp ↔ WhatsApp` (25/4), `Campaigns ↔ Mcp` (4/61),
  `Automations ↔ WhatsApp`, `Contacts ↔ WhatsApp`, `Blacklist ↔ WhatsApp`.
- A volta para `WhatsApp` vem de dois arquivos: `WhatsApp/Callbacks/ConnectorEventReceiver` (conhece Campanhas,
  Contatos, Lista de Bloqueio e Automações) e `ConnectorDispatchGuard` (conhece 4 ferramentas do MCP e 3 classes de
  Campanhas). Isso é o caso clássico para Events/Listeners e para uma lista de guardas registrada no container.
- Entre classes: um ciclo de 31 classes no MCP (`McpApprovals` ↔ `McpApprovedExecution` ↔ ferramentas), 7 em Campanhas
  (repositórios ↔ workflows), 4 em Automações.
- `Campaigns/Panel/*` usa ferramentas do MCP (`McpScheduleEditTools`, `McpGroupPhotoTools`...) porque painel e MCP
  dividem os mesmos ledgers. Não é erro; o nome é que engana: são operações de domínio, não "ferramentas do MCP".

### 3.11 Predicado de acesso copiado — Média (segurança)

`EXISTS (SELECT 1 FROM effective_client_access ...)` aparece 150 vezes em 25 arquivos (76 só em
`CampaignRepository`). Está correto em todos os lugares verificados, mas cada consulta nova depende de lembrar de
copiar. Também: 16 controllers convertem usuário ausente em `userId = 0` (seguro hoje, pois as rotas exigem login,
mas frágil).

### 3.12 Código morto ou sem uso — Média

| Item | Situação |
|---|---|
| `Domain/Automations/AutomationEngine.php` | Sem chamador em produção (ver 3.1; não apagar: falta o executor) |
| `Domain/Groups/CommunityCreationService.php`, `CommunityImportService.php` | Sem uso; duplicam os de Campanhas |
| `McpHttp::request()`, `McpHttp::send()` | Substituídos por `Psr7Bridge` |
| `Domain/Email/EmailQueueOverview`, `EmailManualRetry`, `EmailDeliveryHistory`, `EmailTemplateWriter` | Sem rota nem tela (prontos para uma tela futura?) |
| `Domain/Workers/NullWorkerAuditRecorder.php` | Só usado em teste |
| `public/assets/css/pages/setup.css` | Nenhuma view usa (já anotado no Diário) |

### 3.13 Segurança e autorização — Baixa/Média

- Autorização por middleware (`grupizo.owner`, `grupizo.admin`, `grupizo.full-access`) e filtro de acesso no SQL.
  Funciona, mas não há Policy/Gate: a regra "quem pode o quê" fica implícita em cada consulta.
- 43 `Log::...` gravam `$exception->getMessage()`; mensagens de PDO e do conector podem conter telefone, nome ou
  e-mail (o `AGENTS.md` pede logs sem dados pessoais).
- 17 regex de identificador sem o modificador `D` (aceitam quebra de linha final). Sem impacto hoje (o valor vai
  parametrizado), mas é inconsistente.
- 11 `catch` vazios, todos comentados e intencionais (Redis opcional, auditoria que não bloqueia login). Falta um
  `Log::warning` para a falha não ficar invisível.
- Limite de taxa: login, 2FA, recuperação de senha, convite, token do MCP, webhook e link de campanha têm. OK.
- O `RateLimiter` próprio (`Domain/Auth`) duplica o do Laravel, mas é portado e testado; não mexer agora.

### 3.14 Ausência de testes — Média

- Cobertura de linhas: 71,28% na última medição anotada (piso do CI: 70%; já foi 88,66%).
- 167 classes (20.646 linhas) não aparecem pelo nome em nenhum teste. As rotas cobrem a maioria dos controllers, mas
  ficam descobertas, entre outras: `McpScheduleRouteTools` (701), `McpScheduleEditTools` (674),
  `McpDirectMessageTools` (504), `CampaignModelWorkflow` (496), `Panel/CommunityActions` (466), `McpServerFactory`
  (451), `McpGroupProvisionTools` (444), `McpApprovedExecution` (331), `ConnectorEventReceiver` (318).
- Rotas sem teste: `/` (home), `automation-execution-retry.php`, `automation-webhook.php`.
- Comandos `grupizo:*`: cada um tem 1 ou 2 testes.

### 3.15 Mensagens fixas em português — Baixa

1.201 `throw new ...Exception('texto')` contra 242 com `__()`. Mcp 584 (resposta para a IA, aceitável), Campaigns 260
e Automations 175 (chegam ao usuário do painel). O original também é assim; mudar exige decisão da pessoa.

### 3.16 Componentes de interface repetidos — Baixa

77 `<dialog>` escritos à mão em 28 views (45 com `dialog-close`, 15 `confirm-cancel`), 69 `<label class="field">`.
Só 10 componentes Blade. Candidatos a componente: `x-dialog`, `x-confirm-dialog`, `x-field`. Duplicação real pequena
(2,8%); prioridade baixa e sem mudança visual.

## 4. Arquitetura proposta

Mantém o que o projeto já faz bem. Não introduz Eloquent nos domínios portados, não cria Repository por cima de
Eloquent e não quebra arquivos por tamanho.

```
app/
  Domain/<Área>/                 regra de negócio (como hoje)
    Actions/                     uma ação de tela ou do MCP por classe (padrão de Campaigns/Panel)
    Enums/                       status de ledger, presets, tipos
    Events/  Listeners/          só onde quebra ciclo (callbacks do conector)
    <Área>Repository.php         SQL da área (PDO/Query Builder, como hoje), quebrado por assunto quando passa de ~1.000 linhas
  Console/Commands/              workers de longa duração (um por fluxo assíncrono do original)
  Http/
    Controllers/                 finos: resolvem contexto, chamam a Action, devolvem resposta
    Requests/                    um FormRequest por formulário (inclusive Configurações)
    Middleware/                  como hoje
  Support/
    Validation/                  Rules reutilizáveis (identificador hex, nome, telefone) e limites
    Database/ClientAccess.php    o predicado de effective_client_access num lugar só
  View/Composers/                contexto da barra lateral e do menu de configurações
routes/console.php               agenda (prune de auditoria, checagem de domínios, gatilhos cron)
```

Regras:

1. **Controller:** resolve usuário/cliente, chama uma Action ou serviço, devolve a resposta. Sem SQL, sem regra.
2. **FormRequest:** toda entrada de formulário. Mensagens e ordem do original preservadas (os métodos `...Problem()`
   podem continuar, mas usando as Rules compartilhadas).
3. **Action:** uma operação de negócio. Generaliza o contrato de `CampaignPanelAction` (entrada tipada, resultado
   tipado). Painel e MCP chamam a mesma Action.
4. **Repository:** continua sendo o lugar do SQL portado. Quando há Eloquent simples, usa o Model direto.
5. **Injeção pelo construtor.** `app()` só em service providers e no Blade de layout, e mesmo no Blade é melhor um
   View Composer.
6. **Enum** para todo status persistido e lista fechada.
7. **Events/Listeners** só para desacoplar áreas (conector → Campanhas/Contatos/Automações).
8. **Jobs** só quando a operação já roda fora da requisição no original. Workers com lease e idempotência próprios
   continuam como comandos `artisan`.
9. **Policy/Gate:** adotar quando a regra for por ação ("pode excluir campanha"), não para substituir o filtro de
   cliente no SQL, que continua sendo a barreira principal.
10. **Antes de criar:** procurar implementação equivalente (`grep` por nome e por regra) e reaproveitar.

## 5. Plano de refatoração em etapas

Cada etapa é um PR pequeno, com os testes existentes passando antes e depois, Larastan e PSR-12 verdes, sem mudança
visual. Comportamento novo só com teste e registro no Diário.

| Etapa | Objetivo | Arquivos principais | Gravidade tratada | Risco | Depende de |
|---|---|---|---|---|---|
| 0 | **Rede de segurança:** tirar os 61 testes do `excludePaths` (corrigindo os tipos), medir cobertura por área, teste de contagem de consultas nas telas principais | `phpstan.neon`, `tests/` | 3.2, 3.14 | Baixo | — |
| 1 | **Executores que faltam:** confirmar no original e portar os workers (execução aprovada do MCP, motor de automações e gatilho cron, workflows, domínios), agendar `prune-audit-logs` | `Console/Commands`, `routes/console.php`, `compose.vps.yaml` | 3.1 | **Alto** (comportamento em produção) | Resposta da pessoa |
| 2 | **Base HTTP:** `userId()`/`json()` num trait, contexto da conta via View Composer, fim de `ensureForUser` no Blade | `Http/Controllers`, `View/Composers`, `components/sidebar`, `settings-nav` | 3.5, 3.9 | Baixo | 0 |
| 3 | **Validação compartilhada:** Rules de identificador/nome/telefone, limites em constantes, FormRequests de Configurações, regras de relatório iguais no painel e no MCP | `Support/Validation`, `Http/Requests/Settings` | 3.6, 3.7, 3.13 (regex `D`) | Médio | 0 |
| 4 | **Enums:** status de ledgers do MCP e de workflows, presets de relatório | `Domain/*/Enums` | 3.8 | Médio | 0 |
| 5 | **Controllers enxutos:** levar o padrão `Panel/*Actions` para Números, Grupos, Contatos, Automações e Configurações (Segurança, Equipe) | `Http/Controllers/*`, `Domain/*/Actions` | 3.4, 3.6 | Médio | 2, 3 |
| 6 | **Código morto:** remover os itens confirmados de 3.12 (decidir antes sobre as classes de e-mail) | ver 3.12 | 3.12 | Baixo | 1 |
| 7 | **Acesso ao cliente num lugar só:** `ClientAccess::predicate()` usado pelos repositórios | `Support/Database`, 25 repositórios | 3.11 | Médio | 0 |
| 8 | **MCP:** protocolo de aprovação comum (`byApproval`, `result`, despacho/reconciliação) e injeção pelo construtor no lugar de `app()`/estáticos; `McpServerFactory::handle` vira registro de ferramentas por área | `Domain/Mcp` | 3.3, 3.5, 3.10 | **Alto** (núcleo com ledgers) | 0, 4 |
| 9 | **Callbacks do conector por Events:** `ConnectorEventReceiver` dispara eventos; listeners em cada área; guardas registradas no container | `WhatsApp/Callbacks`, listeners | 3.10 | Médio | 8 |
| 10 | **Arquivos grandes:** `CampaignRepository` dividido por assunto (Disparos, Comunidades, Link, Membros, Mídia); `AutomationEngine::executeNode` vira mapa de executores por tipo de nó (a pasta `Nodes/` já existe); `ReportService::coreMetrics` | ver 3.4 | 3.4 | Médio | 1, 8 |
| 11 | **Logs e falhas:** logar só classe e código da exceção, `Log::warning` nos `catch` vazios | 43 pontos | 3.13 | Baixo | — |
| 12 | **Opcional:** componentes `x-dialog`/`x-field`; tradução das mensagens de domínio que chegam ao painel | views, `lang/` | 3.15, 3.16 | Baixo | Decisão da pessoa |

Ordem sugerida: 0 → 1 → 2 → 3 → 11 → 4 → 5 → 7 → 6 → 8 → 9 → 10 → 12. A etapa 1 vem cedo porque bloqueia a troca na
VPS; as etapas 8 a 10 mexem no núcleo e só fazem sentido com a rede de segurança da etapa 0.

## 6. Decisões que dependem da pessoa

1. Aprovar o plano (todo ou por etapas).
2. Etapa 1: confirmar como o original executa automações, aprovações do MCP, workflows e domínios (worker, cron ou
   na requisição).
3. Classes de e-mail sem tela (3.12): construir a tela ou remover.
4. Etapa 12: traduzir mensagens de domínio (diverge do original) e criar componentes de diálogo/campo.
5. Onde registrar os padrões aprovados: `CLAUDE.md` só inclui o `AGENTS.md`. Sugestão: uma seção "Arquitetura" no
   `AGENTS.md`, que vale para Claude Code, Codex e qualquer outra IA.
