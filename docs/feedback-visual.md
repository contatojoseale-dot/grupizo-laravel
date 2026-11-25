# Feedback visual

Toda operação que espera o servidor mostra, na tela, o que está acontecendo: carregando, enviando, deu certo, falhou.
Este guia descreve os componentes globais que fazem isso e as regras para usar. A obrigação está em
[AGENTS.md](../AGENTS.md), na seção "Feedback visual obrigatório".

Arquivos:

| Papel | Arquivo |
|---|---|
| Tokens e componentes visuais | `public/assets/css/components/feedback.css` |
| Comportamento e API JavaScript | `public/assets/js/feedback.js` (`window.GrupizoFeedback`) |
| Toasts | `public/assets/js/toasts.js` (`window.GrupizoToast`), `resources/views/components/auth-toasts.blade.php` |
| Componentes Blade | `resources/views/components/feedback/{spinner,progress,skeleton}.blade.php` |
| Uploads com progresso | `app/Http/Middleware/UploadProgressRedirects.php` |
| Textos | `lang/*/common.php`, grupo `feedback` (`ClientTranslations::FEEDBACK_KEYS` leva ao JavaScript) |

Os dois layouts (`components/layouts/auth` e `components/layouts/dashboard`) já carregam tudo. Uma página nova não
precisa incluir nada.

## Regras

1. **Estado real, sempre.** Porcentagem só com dado medido: bytes enviados (`xhr.upload`) ou contagem vinda do servidor
   (`/campaigns/operation-progress`). Sem dado, use o indicador indeterminado. Nunca invente progresso nem acrescente
   espera artificial.
2. **Nada pisca.** Indicadores de espera aparecem depois de `--feedback-delay` (200 ms). Respostas rápidas não mostram
   nada além do clique.
3. **Sem clique duplo.** Ação em andamento bloqueia a repetição: `GrupizoFeedback.busy` devolve a mesma promessa; o
   formulário fica com `data-submitting` até a página trocar.
4. **Erro diz o que houve e o que fazer.** Use `GrupizoFeedback.messageFor(error)` ou `notifyError(error)`; não escreva
   "Erro" solto nem use `window.alert`.
5. **Tokens, não números soltos.** Duração, easing, tamanhos e cores de feedback vêm das variáveis de `feedback.css`.
   Não crie `@keyframes` de spinner, shimmer ou barra em CSS de página: use `gz-spin`, `gz-shimmer`, `gz-indeterminate`.
6. **Movimento reduzido.** Com `prefers-reduced-motion: reduce`, spinners ficam parados e pontilhados, o skeleton fica
   estático e a barra indeterminada vira uma faixa parada. Os componentes já fazem isso; animação nova precisa do mesmo.
7. **Acessibilidade.** Espera anunciada com `aria-busy` no contêiner e `role="status"` ou `role="progressbar"` com
   `aria-valuenow` (só quando há valor real). Erros persistentes usam `role="alert"`.

## Tokens (`:root` em `feedback.css`)

| Token | Valor | Uso |
|---|---|---|
| `--motion-instant` | 100 ms | resposta imediata (pressionar) |
| `--motion-fast` | 150 ms | entrada de indicadores, trocas pequenas |
| `--motion-base` | 200 ms | troca de estado, entrada de conteúdo |
| `--motion-slow` | 300 ms | barra de progresso, mudança de layout |
| `--motion-spin` | 700 ms | volta do spinner |
| `--motion-shimmer` | 1500 ms | ciclo do skeleton |
| `--motion-indeterminate` | 1400 ms | ciclo da barra indeterminada |
| `--feedback-delay` | 200 ms | espera antes de mostrar um indicador |
| `--ease-out` | `cubic-bezier(.16, 1, .3, 1)` | entradas |
| `--ease-standard` | `cubic-bezier(.2, 0, 0, 1)` | movimento na tela |
| `--ease-in` | `cubic-bezier(.4, 0, 1, 1)` | saídas |
| `--spinner-size`, `--spinner-stroke` | 1.15em, 2px | spinner |
| `--progress-height`, `--nav-progress-height` | 6px, 2px | barras |
| `--feedback-accent`, `--feedback-track` | ação primária do tema, trilho cinza | barras |
| `--feedback-success`, `--feedback-warning`, `--feedback-error` | verde, âmbar, vermelho | estados finais |
| `--skeleton-base`, `--skeleton-highlight` | cinzas translúcidos | skeleton (servem nos dois temas) |

## Componentes

### Botão ocupado

Automático em formulários que recarregam a página. Para ações por `fetch`:

```js
await GrupizoFeedback.busy(button, () => GrupizoFeedback.json(url, { method: 'POST', json: payload }));
```

O texto do botão some sem mudar a largura, e no lugar entram um anel e o texto da ação na mesma cor
(`.gz-busy-indicator`). O texto vem de `data-busy-label`, sempre de `common.feedback.actions.*`:

```blade
<button data-busy-label="{{ __('common.feedback.actions.saving') }}" type="submit">{{ __('common.save_changes') }}</button>
```

Ações disponíveis: `signing_in`, `signing_out`, `saving`, `creating`, `creating_campaign`, `adding`, `registering`,
`generating`, `deleting`, `removing`, `syncing`, `connecting`, `disconnecting`, `importing`, `sending`, `applying`,
`verifying`, `filtering`, `searching`, `revoking`, `pausing`, `resuming`, `retrying`, `confirming`, `enabling`,
`disabling`, `duplicating`, `moving`, `rejecting`, `approving`, `switching`, `publishing`, `running`, `authorizing`,
`opening`, `processing`. Falta uma? Acrescente nos 3 idiomas. Se o texto não couber na largura original, fica só o
anel (o texto continua anunciado a leitores de tela). Sem `data-busy-label`, fica só o anel. `BusyLabelsTest` falha se
um botão de envio com texto ficar sem rótulo. Se a ação
recarrega a página ao terminar, mantenha o botão ocupado até a página trocar
(`await new Promise(() => {})` depois do `location.reload()`, como em `campaign-broadcasts.js`).

### Requisições

```js
try {
  const data = await GrupizoFeedback.json(url, { cache: 'no-store' });      // GET com prazo de 20 s
  await GrupizoFeedback.json(url, { method: 'POST', json: body, timeout: 8000 }); // CSRF automático
} catch (error) {
  GrupizoFeedback.notifyError(error);           // toast com a mensagem certa
  // ou, para mensagem dentro da tela:
  state.textContent = GrupizoFeedback.messageFor(error);
}
```

`error` é `GrupizoFeedback.RequestError` com `kind` (`timeout`, `network`, `aborted`, `http`), `status` e `payload`
(JSON do servidor). Mensagens por caso: prazo esgotado, sem conexão, sessão expirada (401/419), sem permissão (403),
não encontrado (404), arquivo grande (413), muitas tentativas (429), erro do servidor (5xx). Em 403 e 422 a mensagem
do servidor (`payload.message`) tem prioridade. Para manter o texto próprio da tela em erros HTTP e usar a mensagem
global só em rede e prazo, veja `campaignLoadErrorMessage` em `campaign-detail.js`.

### Skeleton

Só para conteúdo que chega por requisição e tem forma conhecida (listas, detalhes, tabelas).

```js
const done = GrupizoFeedback.skeleton(list, { rows: 4, label: 'Carregando disparos' });
const data = await GrupizoFeedback.json(url);
done();            // tira o skeleton; o conteúdo entra com esmaecer curto (.gz-reveal)
render(data);
```

Em `<tbody>` gera linhas com uma célula por coluna do cabeçalho. No servidor:
`<x-feedback.skeleton :rows="4" label="…" />`.

### Barra de progresso

```blade
<x-feedback.progress :value="null" :label="__('…')" data-op-bar />   {{-- indeterminada --}}
<x-feedback.progress :value="0.42" :label="__('…')" />              {{-- 42%, com aria-valuenow --}}
```

```js
GrupizoFeedback.progress(bar, processed / total); // valor real
GrupizoFeedback.progress(bar, null);              // sem dado: indeterminada
bar.classList.add('is-success' | 'is-warning' | 'is-error');
```

O CSP bloqueia `style` inline, por isso o valor inicial vai em `data-progress` e o `feedback.js` aplica ao carregar.

### Spinner

`<x-feedback.spinner size="sm|md|lg" label="Sincronizando" />`. Com `label`, é anunciado como status; sem, é
decorativo. Ícones que giram durante uma ação usam `animation: gz-spin var(--motion-spin) linear infinite`.

### Toasts

```js
GrupizoToast.show('success' | 'error' | 'info' | 'warning', mensagem, { duration });
```

Sucesso e info somem em 4 s, aviso em 6 s, erro fica até a pessoa fechar. A mesma mensagem não se empilha. O contêiner
é um `popover`, então aparece por cima de diálogos modais abertos.

### Sincronização

`.gz-sync` com `data-state="running|error"` para o estado de uma atualização periódica. Exemplo: Workers mostra
"Sem resposta do servidor…" só enquanto a consulta de 5 em 5 s estiver falhando.

## Comportamentos automáticos

- **Formulário que recarrega a página:** `aria-busy`, cursor de progresso, segundo envio bloqueado e anel no botão
  depois de 200 ms. Envios tratados por JavaScript (`preventDefault` no próprio `submit`), `method="dialog"` e `target`
  externo ficam de fora. `pageshow` limpa o estado ao voltar pelo histórico.
- **Upload:** formulário `multipart/form-data` com arquivo selecionado vai por XHR e mostra a porcentagem real enviada
  dentro do botão. Terminado o envio, volta ao anel (servidor processando). O servidor responde normalmente; o
  middleware `UploadProgressRedirects` troca o redirecionamento por `{"redirect": url}` e o navegador navega, então
  mensagens e erros de validação continuam vindo da sessão. Em falha, o formulário é liberado com o arquivo ainda
  selecionado. Para desligar num formulário: `data-upload-progress="off"`.
- **Navegação:** clique em link interno mostra uma faixa indeterminada no topo se a página demorar mais de 200 ms.
  Links com `download`, `target` externo, âncoras e `data-no-nav-progress` ficam de fora.
- **Conexão:** sem internet, um aviso fica na tela até a conexão voltar; na volta, um toast confirma.

## Auditoria (2026-11-25)

Coberto pelo sistema global:

| Área | Antes | Agora |
|---|---|---|
| Formulários com recarga (todas as telas) | nenhum sinal; clique duplo reenviava | anel, trava, faixa de navegação |
| Uploads (contatos, logo, foto de perfil, imagens de campanha e grupos) | nenhum sinal até a página trocar | porcentagem real no botão; falha preserva o arquivo |
| Gaveta de contato | texto "Carregando…"; qualquer falha virava a mesma mensagem | skeleton; mensagem própria para rede e prazo |
| Histórico de disparos (lista e detalhe) | texto "Carregando…" | skeleton; prazo e mensagens de rede |
| Enquetes (lista e resultado) e engajamento | texto "Carregando…"; erro HTTP mostrava "HTTP 500" em código | skeleton (lista e tabela); mensagens claras |
| Confirmar exclusão e reenviar disparo | botão desabilitado sem sinal | botão ocupado até a página trocar |
| Progresso de operação em Comunidades | barra parada em 0% até o total chegar | barra indeterminada até haver total; cores de fim por token |
| Editor de automações e agendamento de campanha | `window.alert` | toast de erro ou aviso |
| Workers (atualização a cada 5 s) | falha silenciosa, números velhos | aviso enquanto a consulta falha |
| Spinners de sincronizar, convite, nó do editor e teste de nó | quatro `@keyframes` iguais com tempos diferentes | `gz-spin` com `--motion-spin` |
| Toasts | só vinham do servidor | também pelo JavaScript, acima de diálogos |

Ficou como estava, com feedback próprio adequado:

- Seletores de tema e idioma (`theme-selector.js`, `locale-selector.js`): já tratam espera e erro.
- Conexão de número por QR (`accounts.js`): o estado do conector é renderizado a cada consulta.
- Adicionar número à campanha (`campaign-detail.js`): trava própria e diálogo de progresso real.
- Sincronizar grupos e atualizar convite (`groups.js`): ícone girando e estado `is-loading`; só o keyframe foi unificado.
- Instalação (`setup.js`, `setup.css`): página isolada, fora dos layouts.

Pendente para próximas tarefas:

- As demais chamadas `fetch` de `campaign-detail.js` (disponibilidade do link, convites, evasão, listas de grupos e
  Comunidades do WhatsApp, marcação de engajamento) e do editor de automações (`main.js`, `inspector.js`,
  `execution-history.js`) ainda não usam `GrupizoFeedback.request`, então não têm prazo nem mensagens de rede. Ao mexer
  nelas, migre.
- Operações longas no próprio Laravel (importação de CSV, sincronização de grupos) rodam na requisição. Não há worker
  de fila no `docker/` hoje; mover para jobs exige subir `queue:work` na VPS. Ficou em Perguntas abertas no
  `COORDENACAO.md`.

## Como testar

- PHP: `tests/Feature/FeedbackSystemTest.php` e `tests/Feature/UploadProgressRedirectsTest.php`.
- Navegador: os cenários de carregando, sucesso, erro HTTP, timeout, falha de conexão, offline, navegação, upload com
  progresso, envio duplicado e movimento reduzido foram validados com Playwright. Para repetir, atrase ou derrube a
  rota com `page.route` e use `page.clock.fastForward` para o prazo. Durante uma navegação pendente o Chromium não
  responde a capturas nem avaliações; verifique o estado de forma síncrona no clique ou grave vídeo.
