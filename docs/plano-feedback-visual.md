# Plano: feedback visual como estrutura da Grupizo

Auditoria e plano incremental para o pedido de 2026-11-25 (sistema global de feedback, microinterações e central de
tarefas). Base: o que já está em [feedback-visual.md](feedback-visual.md).

## 1. Stack encontrada

| Item | Situação |
|---|---|
| Frontend | Blade + JavaScript sem framework (`public/assets/js`, um arquivo por tela, `defer`). Sem Livewire, Alpine, Inertia, Vite ou `package.json`. |
| Navegação | Página inteira a cada link. Cada tela carrega o próprio CSS e JS. |
| Filas | `QUEUE_CONNECTION=redis` no `.env.example` e tabelas `jobs`/`job_batches` criadas, mas nenhum Job, Event ou Listener em `app/` e nenhum `queue:work` no `docker/`. |
| Broadcasting/Reverb | Não instalados (`config/broadcasting.php` não existe). |
| Trabalho em segundo plano real | Feito fora do Laravel: conector WhatsApp e workers externos consomem `egress_jobs`. Disparos (`campaign_broadcasts` + `_targets`), modelo e configuração de Comunidades, criação de grupos (`campaign_group_provision_operations`) e de Comunidades (`campaign_community_creation_operations`) têm estado no banco. |
| Progresso medido no backend | `App\Domain\Campaigns\OperationProgress`: `total`, `processed`, `succeeded`, `failed`, `unconfirmed`, `terminal`, já com autorização por campanha e usuário. |
| Temas | `dark` e `sky` (claro). |
| Telas com dados | Quase todas renderizadas no servidor (dashboard, grupos, campanhas, contatos, relatórios, configurações). Carregam por JavaScript: gavetas, diálogos de disparos, enquetes, engajamento, listas de grupos e Comunidades do WhatsApp, editor de automações, Workers. |

## 2. O que já existe (não recriar)

| Pedido | Já existe | Falta |
|---|---|---|
| LoadingButton | `GrupizoFeedback.busy` + automático em formulários; anel, largura preservada, trava de duplo envio | texto contextual ("Salvando…") |
| Spinner / CircularProgress | `.gz-spinner` (sm/md/lg), `<x-feedback.spinner>` | anel **determinado** (SVG com valor real) |
| ProgressBar | `.gz-progress`, `<x-feedback.progress>`, `GrupizoFeedback.progress` | contagem e status padronizados (TaskProgress) |
| Skeleton | `GrupizoFeedback.skeleton` (lista e tabela), `<x-feedback.skeleton>` | variantes card e gráfico; aplicar nas áreas assíncronas restantes |
| PageLoader | faixa `.gz-nav-progress` | preservar menu na troca de página |
| Toast / ToastContainer | `GrupizoToast.show` (sucesso, erro, info, aviso), popover sobre diálogos | tipo "processando" atualizável; ícones Lucide no lugar dos glifos |
| LoadingOverlay, EmptyState, ErrorState, StatusIndicator, TaskCenter | — | tudo |
| Tokens | `--motion-*`, `--ease-*`, `--feedback-*` em `feedback.css` | transições dos controles (abas, switches, menus) ainda com valores soltos por arquivo |
| Progresso real | diálogo de operação em Comunidades + uploads | central que sobreviva à troca de página |

## 3. Pontos que mudam o pedido

1. **Skeleton em páginas renderizadas no servidor.** Dashboard, listas de grupos, campanhas e contatos chegam prontas
   no HTML: não há momento de carregamento a cobrir. Para ter skeleton ali, essas áreas teriam de carregar depois da
   página, o que deixa a tela **mais lenta**. Proposta: skeleton só onde o dado chega por requisição (lista acima) e,
   na troca de página, a faixa do topo com o menu preservado.
2. **Menu preservado sem recarga.** Trocar só o miolo por JavaScript (estilo pjax) quebraria as telas, porque cada uma
   inicializa o próprio script ao carregar. Proposta: View Transitions entre documentos (CSS nativo, `@view-transition`)
   com o menu como elemento fixo da transição. A página continua sendo recarregada, mas o menu não pisca. Navegadores
   sem suporte seguem como hoje.
3. **Central de tarefas sem fila.** Não há worker de fila. Mesmo assim, as operações longas de verdade (disparos,
   Comunidades, criação de grupos) já existem no banco com progresso. A central pode ler essas operações, filtradas por
   usuário e cliente, sem nova infraestrutura. Importação de CSV e sincronização de grupos rodam dentro da requisição.
   Para entrarem na central com progresso, viram Jobs, e isso exige `queue:work` na VPS (pergunta aberta no quadro).
4. **Broadcasting/Reverb.** Exigiria um servidor WebSocket a mais na VPS. Para a escala atual, consulta periódica com
   intervalo crescente e pausa com a aba escondida (padrão já usado no progresso de operação) basta.
5. **Funções novas e o repositório de referência.** A central de tarefas e a página de demonstração não existem no
   repositório atual. Pelo `AGENTS.md`, isso precisa do seu aval.
6. **Velocidade do spinner.** Hoje é 700 ms por volta. O pedido sugere 800–1000 ms: passa a 900 ms, num token só.

## 4. Fases

Cada fase fecha com testes (PHP e Playwright), Larastan, CS, commit e Diário, e pode ir para a `main` sozinha.

| Fase | Entrega | Depende de |
|---|---|---|
| **1. Botões com texto contextual** | `data-busy-label` nos botões de ação ("Entrando…", "Salvando…", "Criando campanha…", "Sincronizando…", "Excluindo…", "Conectando…", "Importando…"), chaves em `common.feedback.actions.*` nos 3 idiomas, spinner + texto com largura e altura travadas (texto maior encurta com reticências). Aplicado aos ~25 tipos de botão de envio e aos botões por `fetch`. | — |
| **2. Primitivos que faltam** | `<x-feedback.circular>` (anel determinado/indeterminado), `<x-feedback.overlay>` + `GrupizoFeedback.overlay(seção, texto)` (bloqueia só a seção com `inert` e `aria-busy`), `<x-feedback.empty>` e `<x-feedback.error>` com "Tentar de novo", `<x-feedback.status>` (estados idle/loading/processing/success/error/offline), toast "processando" atualizável e ícones Lucide nos toasts. Spinner a 900 ms. | — |
| **3. Página de demonstração** | `/dev/feedback`, só em ambiente local (rota registrada se `app()->isLocal()`), com todos os componentes e estados simulados no navegador, sem tocar no backend. | aval (item 3.5) |
| **4. Áreas assíncronas restantes** | Migrar as chamadas `fetch` pendentes (campanha, editor de automações) para `GrupizoFeedback.request`; skeleton contextual nas listas de grupos e Comunidades do WhatsApp, editor de automações e Workers; estados vazio, erro e repetir em cada uma. | 1, 2 |
| **5. Microinterações** | Inventário de transições de abas, switches, checkboxes, menus, dropdowns, tooltips, menu lateral e validação; troca dos valores soltos pelos tokens. Sem animação nova onde não há mudança de estado. | 2 |
| **6. Navegação com menu preservado** | View Transitions entre documentos, faixa do topo afinada, sem flash em navegação rápida. | — |
| **7. Central de tarefas (leitura)** | `App\Domain\Tasks\BackgroundTasks` agregando disparos, operações de Comunidades e criação de grupos do usuário e cliente atuais; rota `GET /tasks` (JSON, autorizada, sem dado de outro cliente); painel no menu lateral (a Grupizo não tem cabeçalho no topo) com aguardando, em processamento, concluídas, com falha, progresso, contagens e histórico recente; "tentar de novo" onde o backend já suporta (reenvio de disparo). Consulta com intervalo crescente, pausada com a aba escondida; estado vem do banco, então sobrevive à recarga. | aval (3.3, 3.5) |
| **8. Filas para o que roda na requisição** | Importação de CSV e sincronização de grupos como Jobs (`ShouldQueue`, idempotentes, `$tries`/`$backoff`), progresso gravado e exibido na central; `queue:work` no `docker/` com `retry_after` acima do `--timeout`. | worker na VPS (pergunta aberta) |
| **9. Validação final** | Matriz no Playwright: rede rápida e lenta (CDP), timeout, queda, erro 5xx, operações simultâneas, duplo envio, navegar e recarregar durante tarefa, 375/768/1440 px, temas `dark` e `sky`. | todas |
| **10. Documentação e regras** | Catálogo completo em `feedback-visual.md` (componentes, exemplos, tokens, acessibilidade, integração com backend); as 6 regras permanentes no `CLAUDE.md`, mantendo a seção do `AGENTS.md` para as outras IAs. | todas |

Tempo estimado restante só aparece onde houver taxa medida estável (disparos com contagem real). Em nenhuma fase há
temporizador simulando progresso.

## 5. Decisões pendentes

1. Aprovar a central de tarefas (fase 7) e a página de demonstração (fase 3), que não existem no repositório de
   referência.
2. Subir `queue:work` na VPS para a fase 8, ou deixar CSV e sincronização na requisição por enquanto.
3. Confirmar: sem Reverb; consulta periódica.
4. Confirmar: skeleton só em áreas assíncronas, e View Transitions em vez de trocar o miolo por JavaScript.

## 6. Andamento (2026-11-25)

Decisões da pessoa: central de tarefas e página de demonstração aprovadas; fila fica para a troca da VPS; skeleton só
em áreas assíncronas; consultas periódicas em vez de Reverb.

| Fase | Situação |
|---|---|
| 1. Botões com texto contextual | Feita: 104 botões com `data-busy-label`, vocabulário em `common.feedback.actions` |
| 2. Primitivos | Feita: anel, overlay local, estados vazio/erro/sem conexão, status, toast "processando", spinner 900 ms |
| 3. Demonstração | Feita: `/dev/feedback` (só local) |
| 4. Áreas assíncronas | Feita: listas do WhatsApp, contagens, engajamento, convites, editor de automações, status de conexão |
| 5. Microinterações | Feita: ~350 durações e as curvas nos tokens |
| 6. Navegação com menu preservado | Testada e revertida (abaixo); fica a faixa de navegação |
| 7. Central de tarefas | Feita: disparos e enquetes, `GET /tasks`, painel no menu lateral |
| 8. Filas | Aguardando o worker na VPS |
| 9. Validação | Feita: matriz no Playwright sem falhas |
| 10. Documentação e regras | Feita: `feedback-visual.md`, `CLAUDE.md`, `AGENTS.md` |

**View Transitions.** Funcionam numa página mínima no mesmo Chromium. Nas páginas do painel, o `pageswap` da página
antiga oferece a transição e o `pagereveal` da nova não a recebe, mesmo com a regra `@view-transition` já carregada; o
descarte gera `InvalidStateError` no console a cada navegação. Foram descartados como causa: cabeçalhos (CSP, COOP,
CORP, cache, Permissions-Policy), fontes externas, o nome do menu, elementos duplicados e tempo de pintura (~460 ms).
Bloquear scripts muda o resultado sem padrão estável. Para retomar, comece por uma página do painel reduzida até a
transição voltar a ser recebida.
