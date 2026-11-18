# Arquitetura CSS do Grupizo

Este diretório separa estilos por **responsabilidade**, não apenas pelo nome da tela. O objetivo é permitir que uma alteração compartilhada seja feita uma única vez, sem voltar ao antigo arquivo monolítico.

## Estrutura

```text
css/
├── base.css
├── components/
│   ├── account-management.css
│   ├── brand.css
│   ├── campaign-management.css
│   ├── client-context.css
│   ├── controls.css
│   ├── dashboard-shell.css
│   └── forms.css
└── pages/
    ├── accounts.css
    ├── automation-graph.css
    ├── automations.css
    ├── automations-overview.css
    ├── auth.css
    ├── blacklist.css
    ├── campaign.css
    ├── campaigns.css
    ├── dashboard.css
    ├── groups.css
    ├── join.css
    ├── numbers.css
├── plans.css
└── settings.css
```

### `base.css`

Contém tokens globais, reset, `box-sizing`, tipografia padrão e comportamento básico do documento. Uma regra só deve entrar aqui quando realmente for válida para toda a aplicação.

### `components/`

Contém padrões reutilizados por mais de uma página:

- `dashboard-shell.css`: sidebar fixa, logo, navegação, plano atual, logout e estrutura autenticada;
- `brand.css`: estrutura compartilhada da marca, do ícone e das imagens da assinatura visual;
- `account-management.css`: limites, estados vazios, conexão e QR Code compartilhados entre clientes e números;
- `campaign-management.css`: status e etapas de formulário compartilhados entre a lista e a área interna das campanhas;
- `client-context.css`: seletor do cliente ativo na sidebar e modais de seleção, criação, edição e exclusão;
- `forms.css`: campos e primitivas comuns de formulários;
- `controls.css`: botões compartilhados, rótulos, bloqueios de recurso, alertas, diálogos de confirmação e upload de arquivos.

Se um mesmo componente aparecer em duas ou mais telas, ele deve ser movido para esta pasta. Evite copiar o seletor para cada página.

### `pages/`

Cada arquivo contém somente a composição específica daquela página:

| Arquivo | Responsabilidade |
| --- | --- |
| `auth.css` | Login, cadastro, recuperação e confirmação de conta |
| `blacklist.css` | Lista de bloqueio global da conta, pesquisa, listagem e diálogos de proteção |
| `dashboard.css` | Página inicial autenticada |
| `groups.css` | Catálogo de grupos, filtros, cartões e modais operacionais |
| `plans.css` | Comparação e estados dos planos |
| `accounts.css` | Cartões e composição da página de clientes |
| `automations.css` | Base da central, cartões, modelos e modais de fluxos |
| `automations-overview.css` | Métricas, consumo do plano, pastas, filtros e composição do overview |
| `automation-graph.css` | Canvas, nodes genéricos, seletor, inspector e execuções do editor visual |
| `numbers.css` | Números, conexão e configuração em massa |
| `campaigns.css` | Listagem, pesquisa, filtros e paginação de campanhas |
| `campaign.css` | Área interna da campanha, Comunidades, disparos, boas-vindas, rascunhos e agendamentos |
| `join.css` | Tela pública do link inteligente |
| `settings.css` | Navegação interna, conta, empresa, equipe, integrações, preferências e cobrança |

## Ordem de carregamento

A cascata deve seguir sempre esta ordem:

1. `base.css`;
2. componentes globais;
3. componentes compartilhados pela família de páginas;
4. CSS específico da página.

As páginas autenticadas usam [`includes/dashboard-head.php`](../../../includes/dashboard-head.php), e as páginas de autenticação usam [`includes/head.php`](../../../includes/head.php). Ambos delegam as tags `<link>` para [`includes/stylesheets.php`](../../../includes/stylesheets.php).

O include de estilos também adiciona `?v=<filemtime>` automaticamente. Assim, quando um CSS muda, o navegador recebe a nova versão sem precisar alterar manualmente o link.

Exemplo de página autenticada sem componente de família:

```php
$pageTitle = 'Dashboard';
$pageStyles = ['pages/dashboard.css'];
require dirname(__DIR__) . '/includes/dashboard-head.php';
```

Exemplo com componente compartilhado:

```php
$pageTitle = 'Campanhas';
$pageStyles = ['components/campaign-management.css', 'pages/campaigns.css'];
require dirname(__DIR__) . '/includes/dashboard-head.php';
```

## Onde adicionar uma nova regra

Use esta decisão rápida:

1. Afeta tokens, reset ou todo o documento? Use `base.css`.
2. É um padrão usado por mais de uma página? Use `components/`.
3. Existe apenas em uma tela? Use o arquivo correspondente em `pages/`.
4. A regra começou em uma página e passou a ser reutilizada? Mova-a para `components/`; não duplique.

## Convenções

- Prefira classes semânticas e específicas do domínio, como `.campaign-card`.
- Evite seletores globais de tag fora de `base.css`.
- Evite `!important`; use-o apenas para estados utilitários realmente necessários, como `[hidden]`.
- Mantenha os estados próximos do componente: `.is-active`, `.is-selected`, `.is-disabled`.
- Coloque os breakpoints junto das regras da mesma responsabilidade.
- Preserve a ordem visual: estrutura, conteúdo, estados, interações e responsividade.
- Documente o **motivo** de uma solução incomum; não repita em comentário o que o seletor já diz.
- Não use `@import`: as folhas são carregadas por `<link>`, permitindo downloads paralelos.

## Criando uma nova página

1. Crie `pages/nova-pagina.css` com um comentário de responsabilidade no topo.
2. Declare os componentes necessários e o arquivo da página em `$pageStyles`.
3. Reutilize `dashboard-head.php` ou `head.php`, conforme o contexto.
4. Verifique desktop e os breakpoints de `760px` e `480px`.
5. Confirme que não duplicou um componente já existente.

## Manutenção

Antes de alterar um estilo compartilhado, pesquise o seletor em todo o projeto:

```powershell
rg "nome-do-seletor" public includes
```

Se a mudança for visualmente ampla, teste pelo menos login, dashboard, contas, números, listagem de campanhas e uma campanha aberta — com a sidebar expandida e minimizada.
