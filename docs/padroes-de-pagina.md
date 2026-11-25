# Padrões de página do painel

Toda tela do painel segue a mesma estrutura, para os blocos ficarem do mesmo tamanho e no mesmo lugar de uma tela
para outra.

| Camada | Onde | O que define |
|---|---|---|
| Contêiner | `components/dashboard-shell.css` (`--page-max-width`, `--page-gutter`, `--page-pad-*`, `--page-title-*`) | largura de 1440 px, margens laterais, topo e tamanho do título |
| Padrões | `components/page-patterns.css` (`--page-header-gap`, `--page-desc-size`, `--control-*`, `--button-font-size`, `--empty-min-height`) | cabeçalho, números de resumo, botões, campos de filtro, estados vazios |
| Cores | `components/themes.css` e o CSS de cada página | cores dos temas `dark` e `sky` |
| Feedback | `components/feedback.css` | espera, progresso, toasts (ver `feedback-visual.md`) |

`page-patterns.css` carrega depois das folhas das páginas. Ele define geometria e tipografia; as cores continuam com
os temas.

## Estrutura de uma tela

```blade
<main class="minha-tela-main">
    <header class="minha-tela-header">
        <div>
            <h1>{{ __('…') }}</h1>
            <p>{{ __('…') }}</p>                       {{-- descrição, opcional --}}
        </div>
        <div class="client-limit"><strong>…</strong><span>…</span></div>   {{-- números ou ações, opcional --}}
    </header>
    …
</main>
```

- **Cabeçalho:** título e descrição à esquerda; números e ações à direita, alinhados pelo topo. O título fica na mesma
  altura (48 px do topo) em todas as telas. Descrição em 14 px, até 70 caracteres por linha. Sem rótulo em maiúsculas
  acima do título.
- **Números de resumo:** valor em cima (20 px, Sora), rótulo embaixo (11 px).
- **Botões e campos de filtro:** 44 px de altura, raio de 10 px, texto de 12 px nos botões e 13 px nos campos.
- **Estados vazios:** altura mínima de 280 px, respiro de 48 px, título de 17 px e texto de 13 px; a ação usa o botão
  principal azul. Quando o vazio é um bloco próprio da página, ganha a mesma moldura dos cartões.

## Tela nova

1. Use `main` com a classe da página (o contêiner vem da regra comum de `dashboard-shell.css`).
2. Acrescente a classe do cabeçalho, das caixas de número, da barra de filtro e do estado vazio nas listas de
   `page-patterns.css`, em vez de definir altura, raio, tamanho de texto ou largura no CSS da página.
3. Não defina `max-width`, `margin: auto` ou padding lateral no `main` nem em blocos internos.
4. Confira com o Playwright que o título começa a 48 px do topo e que não há rolagem horizontal em 375, 768 e
   1440 px, nos dois temas.
