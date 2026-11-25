# Feedback visual

Toda operação que espera o servidor mostra o que está acontecendo: carregando, enviando, deu certo, falhou. Este guia
é o catálogo dos componentes globais que fazem isso, com exemplos, tokens, padrões de animação, acessibilidade e as
regras de integração com o backend. A obrigação está no [AGENTS.md](../AGENTS.md) (seção "Feedback visual
obrigatório") e no [CLAUDE.md](../CLAUDE.md). A página `/dev/feedback`, que só existe em ambiente local, mostra todos os
estados sem chamar o servidor.

Os dois layouts (`components/layouts/auth` e `components/layouts/dashboard`) já carregam tudo. Uma página nova não
inclui nada.

| Papel | Arquivo |
|---|---|
| Tokens e componentes visuais | `public/assets/css/components/feedback.css` |
| Comportamento e API JavaScript | `public/assets/js/feedback.js` (`window.GrupizoFeedback`) |
| Toasts | `public/assets/js/toasts.js` (`window.GrupizoToast`), `components/auth-toasts.blade.php`, `components/feedback/toast-icons.blade.php` |
| Componentes Blade | `resources/views/components/feedback/*.blade.php` |
| Central de tarefas | `app/Domain/Tasks/BackgroundTasks.php`, `GET /tasks`, `public/assets/js/task-center.js`, `components/task-center.css` |
| Uploads com progresso | `app/Http/Middleware/UploadProgressRedirects.php` |
| Textos | `lang/*/common.php` (grupo `feedback`), `lang/*/tasks.php`; `ClientTranslations::FEEDBACK_KEYS` e `TASK_KEYS` levam ao JavaScript |
| Demonstração | `resources/views/dev/feedback.blade.php`, `public/assets/js/dev-feedback.js` |

## Regras

1. **Estado real, sempre.** Porcentagem só com dado medido: bytes enviados (`xhr.upload`) ou contagem do backend
   (`OperationProgress`, `BackgroundTasks`). Sem dado, indicador indeterminado. Nenhum temporizador simula progresso e
   nenhuma espera é artificial. Tempo restante só aparece onde houver taxa medida e estável; hoje não há, então não
   aparece.
2. **Nada pisca.** Indicadores de espera aparecem depois de `--feedback-delay` (200 ms). Respostas rápidas não mostram
   nada além do clique.
3. **Sem repetição.** Ação em andamento bloqueia a repetição (`GrupizoFeedback.busy` devolve a mesma promessa;
   formulários ficam com `data-submitting`). Consultas periódicas são uma por vez.
4. **Erro diz o que houve e o que fazer.** `GrupizoFeedback.messageFor(error)` ou `notifyError(error)`; nunca
   `window.alert`. Erros ficam na tela até a pessoa fechar.
5. **Reutilize.** Antes de criar um indicador, procure aqui. Nenhuma página cria `@keyframes` de spinner, shimmer ou
   barra: use `gz-spin`, `gz-shimmer`, `gz-indeterminate`, `gz-pulse`, `gz-fade-in` e os tokens.
6. **Movimento reduzido e ARIA** em todo indicador (ver Acessibilidade).

## Catálogo

Os nomes da coluna "Conceito" são os do pedido original; a coluna "Na Grupizo" é o que existe de fato.

| Conceito | Na Grupizo | Onde |
|---|---|---|
| LoadingButton | `data-busy-label` + `GrupizoFeedback.busy` (formulários: automático) | feedback.js |
| Spinner | `<x-feedback.spinner size="sm\|md\|lg" label>`, `.gz-spinner` | feedback.css |
| CircularProgress | `<x-feedback.circular :value size :show-value label>`, `.gz-circular` | feedback.css |
| ProgressBar | `<x-feedback.progress :value label>`, `.gz-progress`, `GrupizoFeedback.progress` | feedback.css/js |
| Skeleton, SkeletonCard, SkeletonTable | `GrupizoFeedback.skeleton(container)` (lista, grid ou `<tbody>`), `<x-feedback.skeleton>`, `.gz-skeleton--inline` | feedback.css/js |
| PageLoader | faixa `.gz-nav-progress` (automática em links internos e formulários) | feedback.js |
| LoadingOverlay | `GrupizoFeedback.overlay(seção, texto)` | feedback.js |
| Toast, ToastContainer | `GrupizoToast.show(tipo, mensagem)` com `update()`; contêiner popover | toasts.js |
| TaskProgress, TaskCenter | central "Tarefas" no menu lateral | task-center.js |
| EmptyState, ErrorState | `<x-feedback.state type="empty\|error\|offline">`, `GrupizoFeedback.state`, `errorState` | feedback.js |
| StatusIndicator | `<x-feedback.status state label>`, `.gz-status` | feedback.css |
| Alert (aviso fixo) | `<x-alert type="error\|success\|pending\|info">` | feedback.css |

### Botão ocupado (LoadingButton)

Formulários que recarregam a página recebem o estado sozinhos. Para ações por `fetch`:

```js
await GrupizoFeedback.busy(button, () => GrupizoFeedback.json(url, { method: 'POST', json: payload }));
```

O texto some sem mudar o tamanho do botão e no lugar entram o anel e o texto da ação, na cor original. O texto vem de
`data-busy-label`, sempre de `common.feedback.actions.*`:

```blade
<button data-busy-label="{{ __('common.feedback.actions.saving') }}" type="submit">{{ __('common.save_changes') }}</button>
```

Ações: `signing_in`, `signing_out`, `saving`, `creating`, `creating_campaign`, `adding`, `registering`, `generating`,
`deleting`, `removing`, `syncing`, `connecting`, `disconnecting`, `importing`, `sending`, `applying`, `verifying`,
`filtering`, `searching`, `revoking`, `pausing`, `resuming`, `retrying`, `confirming`, `enabling`, `disabling`,
`duplicating`, `moving`, `rejecting`, `approving`, `switching`, `publishing`, `running`, `authorizing`, `opening`,
`processing`. Falta uma? Acrescente nos 3 idiomas. Se o texto não couber, fica só o anel (o texto continua anunciado).
`BusyLabelsTest` falha se um botão de envio com texto ficar sem rótulo. Se a ação recarrega a página ao terminar,
mantenha o botão ocupado até a troca (`await new Promise(() => {})` depois do `location.reload()`, como em
`campaign-broadcasts.js`). Em uploads, o texto vira a porcentagem enviada ("Importando… 42%") com a barra na base.

### Requisições

```js
try {
  const data = await GrupizoFeedback.json(url, { cache: 'no-store' });             // GET, prazo de 20 s
  await GrupizoFeedback.json(url, { method: 'POST', json: body, timeout: 8000 });  // CSRF automático
} catch (error) {
  GrupizoFeedback.notifyError(error);              // toast
  state.textContent = GrupizoFeedback.messageFor(error); // ou mensagem dentro da tela
}
```

`error` é `GrupizoFeedback.RequestError` com `kind` (`timeout`, `network`, `aborted`, `http`), `status` e `payload`.
Mensagens: prazo esgotado, sem conexão, sessão expirada (401/419), sem permissão (403), não encontrado (404), arquivo
grande (413), muitas tentativas (429), erro do servidor (5xx); em 403 e 422 vale `payload.message`. Para manter o texto
próprio da tela em erros HTTP, veja `campaignLoadErrorMessage` (`campaign-detail.js`) e `apiRequest`
(`automation-editor/api.js`). POSTs que não podem ser abortados sem risco (a ação pode já ter sido gravada) ficam com
`fetch` direto e comentário explicando: adicionar número à campanha e apagar ou reenviar disparo.

### Skeleton

Só onde o dado chega por requisição e tem forma conhecida. Páginas montadas no servidor não usam skeleton: o conteúdo
já vem no HTML, e carregar depois deixaria a tela mais lenta.

```js
const done = GrupizoFeedback.skeleton(list, { rows: 4, label: 'Carregando disparos' });
const data = await GrupizoFeedback.json(url);
done();          // tira o skeleton; o conteúdo entra com esmaecer curto (.gz-reveal)
render(data);
```

Em contêiner com `display: grid` as linhas entram nas colunas dele (mesma forma da lista final); em `<tbody>`, uma
célula por coluna do cabeçalho. Número dentro do texto: `<span class="gz-skeleton gz-skeleton--inline">`.

### Barra de progresso e progresso circular

```blade
<x-feedback.progress :value="null" :label="__('…')" />                 {{-- indeterminada --}}
<x-feedback.progress :value="0.42" :label="__('…')" />                 {{-- 42%, aria-valuenow --}}
<x-feedback.circular size="lg" :value="0.68" :show-value="true" :label="__('…')" />
```

```js
GrupizoFeedback.progress(elemento, processed / total); // barra ou anel, valor real
GrupizoFeedback.progress(elemento, null);              // sem dado: indeterminado
elemento.classList.add('is-success' | 'is-warning' | 'is-error');
```

O CSP bloqueia `style` inline: o valor inicial vai em `data-progress` e o `feedback.js` aplica ao carregar.

### Overlay local

```js
const release = GrupizoFeedback.overlay(cartao, 'Atualizando o cartão');
try { await operacao(); } finally { release(); }
```

Cobre só a seção (`inert` nos filhos, `aria-busy`, fundo `--overlay-scrim`, aparece depois de 200 ms). Overlay da tela
inteira não existe de propósito: diálogos modais já cumprem esse papel quando o bloqueio total é necessário.

### Estados vazio, erro e sem conexão

```js
GrupizoFeedback.state(lista, { title: 'Nenhum disparo ainda', message: 'Os disparos aparecem aqui.' });
GrupizoFeedback.errorState(lista, error, () => carregar());  // mensagem certa + "Tentar de novo" ocupado
```

```blade
<x-feedback.state type="error" :title="…" :message="…"><button …>…</button></x-feedback.state>
```

### Toasts

```js
GrupizoToast.show('success' | 'error' | 'info' | 'warning' | 'processing', mensagem, { duration });
const toast = GrupizoToast.show('processing', 'Sincronizando grupos…');
toast.update('success', 'Grupos sincronizados.');   // mesmo toast, novo estado
```

Sucesso e info somem em 4 s, aviso em 6 s; erro e processando ficam até fechar ou mudar. A mesma mensagem não se
empilha. Ícones Lucide (`circle-check`, `circle-x`, `info`, `triangle-alert`, `loader-circle`). O contêiner é um
popover e aparece por cima de diálogos abertos.

### Status

`<x-feedback.status state="idle|processing|success|warning|error|offline" :label="…" />`: ponto + texto; o ponto
pulsa só em `processing`.

### Aviso fixo na página

`<x-alert type="error|success|pending|info">mensagem</x-alert>`: o resultado de um formulário que recarregou a página
(erro de validação, login bloqueado, sucesso ao salvar). Ícone Lucide por tipo (`circle-alert`, `circle-check`,
`loader-circle`, `info`), `role="alert"` só no erro e `role="status"` nos demais; o ícone de `pending` gira (mais devagar
com movimento reduzido). Funciona no login e no painel. Não escreva `!`, `✓` ou `i` como ícone em texto: nos círculos
de nota, use `<x-lucide-… class="note-icon" />`.

### Central de tarefas

Item "Tarefas" no menu lateral, com o número de tarefas ativas e um popover nativo (`popovertarget`). Mostra disparos e
enquetes aguardando, em andamento e das últimas 24 horas: progresso, "680 de 1.000 destinos", falhas, sem
confirmação, status e link para a campanha. Quando uma tarefa termina com a página aberta, um toast avisa.

## Comportamentos automáticos

- **Formulário que recarrega a página:** `aria-busy`, cursor de progresso, segundo envio bloqueado e o botão ocupado
  depois de 200 ms. Ficam de fora envios tratados por JavaScript (`preventDefault` no próprio `submit`),
  `method="dialog"` e `target` externo. `pageshow` limpa o estado ao voltar pelo histórico.
- **Envio bloqueado pela CSP (`form-action`):** o navegador não navega nem avisa a página; o evento
  `securitypolicyviolation` solta os formulários em envio e os botões ocupados e mostra `common.feedback.blocked`.
- **Upload:** formulário `multipart/form-data` com arquivo vai por XHR, com a porcentagem real no botão; depois do
  envio, anel (servidor processando). O middleware `UploadProgressRedirects` troca o redirecionamento por
  `{"redirect": url}`, então mensagens e validação continuam vindo da sessão. Em falha, o formulário volta com o
  arquivo selecionado. Desligar: `data-upload-progress="off"`.
- **Navegação:** link interno mostra a faixa indeterminada no topo se a página demorar mais de 200 ms. Ficam de fora
  `download`, `target` externo, âncoras e `data-no-nav-progress`.
- **Conexão:** sem internet, um aviso fica até a conexão voltar; na volta, um toast confirma.

## Estados obrigatórios

| Estado | Como aparece |
|---|---|
| Idle | conteúdo normal; `<x-feedback.status state="idle">` quando houver status |
| Loading | skeleton (conteúdo por requisição), faixa de navegação (troca de página), spinner (componente pequeno) |
| Processing | botão ocupado com texto da ação, overlay local, toast `processing`, barra/anel com valor real |
| Success | toast de sucesso ou mensagem da sessão; barra `is-success` |
| Error | `errorState` ou mensagem na tela; toast de erro que não some sozinho |
| Empty | `GrupizoFeedback.state` / `<x-feedback.state>` com o que fazer |
| Disabled | atributo `disabled` do controle; ocupado usa `aria-busy` e não `disabled` (não tira o botão do envio) |
| Retry | "Tentar de novo" do `errorState`, com o próprio botão ocupado |
| Offline | aviso persistente de conexão perdida; `errorState` vira `offline` quando a falha é de rede sem internet |

## Design tokens (`:root` em `feedback.css`)

| Token | Valor | Uso |
|---|---|---|
| `--motion-instant` | 100 ms | resposta imediata (pressionar) |
| `--motion-fast` | 150 ms | hover, entrada de indicadores |
| `--motion-base` | 200 ms | troca de estado, menus, conteúdo novo |
| `--motion-slow` | 300 ms | barras, painéis e elementos maiores |
| `--motion-spin` | 900 ms | uma volta do spinner |
| `--motion-spin-reduced` | 2400 ms | uma volta do spinner com movimento reduzido |
| `--motion-shimmer` | 1500 ms | ciclo do skeleton |
| `--motion-indeterminate` | 1400 ms | ciclo da barra indeterminada |
| `--feedback-delay` | 200 ms | espera antes de mostrar um indicador |
| `--ease-out` | `cubic-bezier(.16, 1, .3, 1)` | entradas |
| `--ease-standard` | `cubic-bezier(.2, 0, 0, 1)` | movimento na tela |
| `--ease-in` | `cubic-bezier(.4, 0, 1, 1)` | saídas |
| `--ease-in-out` | `cubic-bezier(.77, 0, .175, 1)` | ícones animados do menu |
| `--spinner-size`, `--spinner-stroke` | 1.15em, 2px | spinner |
| `--circular-size`, `--circular-stroke` | 40px, 3.5 | anel (sm 20px, lg 64px) |
| `--progress-height`, `--nav-progress-height` | 6px, 2px | barras |
| `--feedback-accent`, `--feedback-track` | ação primária do tema, trilho cinza | barras e anéis |
| `--feedback-success`, `--feedback-warning`, `--feedback-error` | verde, âmbar, vermelho | estados finais |
| `--skeleton-base`, `--skeleton-highlight` | cinzas translúcidos | skeleton (servem nos dois temas) |
| `--overlay-scrim` | superfície do tema a 72% | fundo do overlay local |
| `--status-dot` | 8px | ponto do status |

Todas as `transition` e `animation` do painel usam esses tokens (26 arquivos convertidos); valores abaixo de 20 ms
(movimento reduzido) e ciclos longos são exceções intencionais.

## Padrões de animação

- Movimento só para estado: confirmar uma ação, mostrar uma troca, indicar espera. Nada de entrada em cascata nas
  páginas.
- Entrada com `--ease-out`, saída mais curta com `--ease-in`; propriedades `transform` e `opacity`.
- Texto e anel do botão nunca se sobrepõem: o texto some (120 ms) e só então o anel entra.
- Hover move um filho, nunca o elemento que recebe o ponteiro.
- Troca de página: só a faixa do topo. View Transitions entre documentos foram testadas e revertidas (descarte
  instável com erro no console; detalhes em `docs/plano-feedback-visual.md`).

## Acessibilidade

- Espera: `aria-busy="true"` no contêiner ou botão; texto do botão anunciado num live region único.
- Progresso: `role="progressbar"` com `aria-valuenow` só quando há valor real; com rótulo (`aria-label`).
- Status e toasts: `role="status"` (educado) ou `role="alert"` (erro); toasts pausam ao receber foco ou ponteiro.
- Overlay: `inert` nos filhos da seção bloqueada.
- Movimento reduzido: spinner, anel do botão e ícones que giram continuam, mais lentos (`--motion-spin-reduced`, 2,4 s
  por volta), para a espera não parecer tela travada; skeleton estático, barra indeterminada vira faixa parada,
  sem escala na troca do olho da senha, sem deslocamento no painel de tarefas.

## Integração com o backend

- **Progresso real:** operações em várias Comunidades usam `App\Domain\Campaigns\OperationProgress` (banco + conector
  ao vivo). A classificação de cada destino (`OperationProgress::targetResult`) é a mesma no modal e na central.
- **Central de tarefas:** `App\Domain\Tasks\BackgroundTasks::recentForUser` lista só campanhas de clientes em
  `effective_client_access` do usuário e, havendo cliente selecionado, só dele. Contagens numa consulta agregada por
  status de destino; até 5 disparos em andamento consultam o conector ao vivo, e uma consulta lenta (mais de 1,5 s)
  faz as demais usarem o banco. `GET /tasks` responde `no-store`.
- **Consultas periódicas:** `setTimeout` encadeado (nunca `setInterval` sem trava), pausa com a aba escondida,
  intervalo crescente em falha, prazo em cada requisição. Central: 3 s aberta, 15 s com tarefa ativa, 60 s sem.
- **Novo tipo de tarefa:** acrescente a fonte em `BackgroundTasks` (mesmo formato de tarefa) com o filtro de acesso,
  e o texto em `lang/*/tasks.php`.
- **Filas:** CSV e sincronização de grupos ainda rodam na requisição. Quando a VPS tiver `queue:work`, viram Jobs com
  progresso gravado e entram na central (decisão registrada no `COORDENACAO.md`).

## Auditoria

| Área | Antes | Agora |
|---|---|---|
| Formulários com recarga | nenhum sinal; clique duplo reenviava | botão com texto da ação, trava, faixa de navegação |
| Uploads | nenhum sinal até a página trocar | porcentagem real; falha preserva o arquivo |
| Gaveta de contato, disparos, enquetes, engajamento | "Carregando…"; erro HTTP aparecia como "HTTP 500" | skeleton no formato do conteúdo; mensagens claras |
| Listas de grupos e Comunidades do WhatsApp | "Consultando…"; erro sem nova tentativa | skeleton em grid; erro com "Tentar de novo" |
| Contagem de membros | sem estado | skeleton em linha |
| Aplicar tag no engajamento | erro escrito dentro do botão | botão ocupado e toast |
| Progresso de operação em Comunidades | parado em 0% até o total chegar | indeterminado até haver total |
| Editor de automações | `window.alert`; consultas sem prazo; escuta de webhook empilhava consultas | toasts; `apiRequest` com prazo; uma consulta por vez |
| Status de conexão do número | consulta a cada 3 s sem trava | uma por vez, com prazo |
| Workers | falha silenciosa | aviso enquanto a consulta falha |
| Tarefas longas | só visíveis no diálogo da campanha | central no menu, sobrevive à recarga |
| Durações e easings | ~350 valores soltos, 10 curvas | tokens |

Ficou com tratamento próprio adequado: seletores de tema e idioma, instalação (`setup.js`, página isolada) e checagem
de senha vazada no cadastro.

## Como testar

- PHP: `FeedbackSystemTest`, `UploadProgressRedirectsTest`, `BusyLabelsTest`, `DevFeedbackPageTest`, `TaskCenterTest`.
- Navegador (Playwright): carregando, sucesso, erro HTTP, timeout (`page.clock.fastForward`), queda de conexão
  (`route.abort`), offline (`context.setOffline`), rede lenta (CDP `Network.emulateNetworkConditions`), operações
  simultâneas, envio duplicado, navegação e recarga durante tarefas, 375/768/1440 px, temas `dark` e `sky`, movimento
  reduzido. Durante uma navegação pendente o Chromium não responde a capturas nem avaliações: grave o estado em
  `sessionStorage` no momento em que ele aparece, mantenha a página viva cancelando o envio num ouvinte registrado
  depois do `feedback.js`, ou grave vídeo.
