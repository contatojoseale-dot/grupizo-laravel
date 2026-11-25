# Regras para agentes de IA neste repositório

Mais de uma IA (Claude Code, Codex e outras) trabalha neste projeto, às vezes ao mesmo tempo. O arquivo
[COORDENACAO.md](COORDENACAO.md) é o quadro compartilhado: é por ele que uma sabe o que a outra fez, onde parou e o
que está em andamento. Estas regras valem para todas.

## Base: o repositório atual é a referência

Este projeto reescreve a Grupizo em Laravel. O repositório atual (`contatojoseale-dot/grupizo`, pasta
`D:\codigo\grupizo-selfhost-phase2-installer`) é a referência para tudo o que o sistema faz e para a aparência dele.
Antes de construir qualquer tela ou função, leia como ela funciona lá.

- **Design idêntico.** Use o mesmo CSS (`public/assets/css`), o mesmo JavaScript (`public/assets/js`), os mesmos
  ícones, cores, espaçamentos, componentes (campos flutuantes, diálogos, sidebar, tabelas) e os mesmos textos e
  traduções (`resources/locales`). A tela nova deve ficar visualmente igual à antiga. Melhorias visuais só com pedido da
  pessoa.
- **Mesmas funções e regras.** Cada tela, ação, validação, permissão, mensagem de erro e caso de borda que existe lá
  precisa existir aqui, com o mesmo comportamento. Os testes do repositório atual (`tests/suite.txt`, `tests/Unit`,
  `whatsapp-connector/scripts`) descrevem esse comportamento: cada um precisa ter um teste correspondente aqui.
- **Lógica difícil copiada, não reinventada.** Workflows de comunidade, disparos, ledgers do conector, MCP, automações,
  2FA, bloqueio de login, reserva de vagas do link de campanha: copie a classe, adapte ao Laravel (namespace, injeção de
  dependências, `config()`, `DB`) e traga os testes. Mudanças de comportamento só depois de o teste da versão copiada
  passar, e com registro no Diário.
- **Na dúvida, o repositório atual decide.** Se a função existe lá, faça igual. Se não existe, pergunte à pessoa antes
  de inventar.
- **O repositório atual não é alterado** por quem trabalha aqui. Ele só é lido.

## Boas práticas obrigatórias

**Laravel e arquitetura**

- Convenções do Laravel: rotas nomeadas, controllers finos, validação em `FormRequest`, autorização em `Policy` ou
  `Gate`, views Blade com componentes, configuração só via `config()` (nunca `env()` fora de `config/`).
- Regras de negócio em classes de domínio (`app/Domain/<Área>`), não em controllers nem em views.
- Uma responsabilidade por classe e por método. Dependências recebidas por injeção, não instanciadas no meio do código.
- Nomes claros em inglês no código (classes, métodos, variáveis); textos para o usuário sempre via traduções.

**Código**

- `declare(strict_types=1)`, tipos em todos os parâmetros, retornos e propriedades, e PHPDoc com o tipo dos arrays.
- Sem código morto, sem duplicação e sem comentário que só repete o código. Comentários explicam o porquê.
- Erros tratados de propósito: exceções específicas, nada de `catch` vazio, nada de esconder falha do usuário.
- Banco: transações onde houver mais de uma escrita relacionada, consultas parametrizadas (nunca concatenar entrada do
  usuário em SQL), índices para as consultas novas e nada de N+1.

**Segurança**

- Toda rota do painel exige login e confere que o recurso pertence ao cliente e à empresa do usuário. O isolamento
  entre clientes é inegociável.
- CSRF em todo formulário, saída escapada no Blade (`{{ }}`; `{!! !!}` só com HTML já sanitizado), limites de taxa em
  login e endpoints públicos, uploads validados por tipo real e tamanho.
- Segredos só no `.env`, nunca no código, no log ou no `COORDENACAO.md`. Logs sem dados pessoais.

**Padrões de página**

- Telas do painel seguem `docs/padroes-de-pagina.md`: contêiner de `components/dashboard-shell.css` e cabeçalho,
  números de resumo, botões, campos de filtro e estados vazios de `components/page-patterns.css`. Não defina largura,
  altura de controle, raio ou tamanho de texto desses elementos no CSS da página; acrescente a classe nas listas comuns.

**Feedback visual obrigatório**

Toda operação que espera o servidor (formulário, `fetch`, upload, consulta periódica, tarefa em segundo plano) mostra
o estado na tela, usando os componentes globais descritos em [docs/feedback-visual.md](docs/feedback-visual.md):

- Requisições por `GrupizoFeedback.request` ou `GrupizoFeedback.json` (prazo, CSRF e erros classificados), nunca
  `fetch` cru em código novo. Erros com `GrupizoFeedback.messageFor` ou `notifyError`; nada de `window.alert`.
- Botões de ação assíncrona com `GrupizoFeedback.busy` (estado ocupado e bloqueio de clique duplo). Formulários que
  recarregam a página e uploads já recebem isso sozinhos; não desabilite nem troque o texto do botão à mão.
- Conteúdo carregado por requisição com `GrupizoFeedback.skeleton` ou `<x-feedback.skeleton>`; progresso com
  `<x-feedback.progress>` e `GrupizoFeedback.progress`. Porcentagem só com dado real; sem dado, indicador
  indeterminado. Nada de espera artificial.
- Duração, easing, tamanhos e cores de feedback vêm dos tokens de `public/assets/css/components/feedback.css`. Não crie
  `@keyframes` de spinner, shimmer ou barra em CSS de página.
- `prefers-reduced-motion` e ARIA (`aria-busy`, `role="status"`, `role="progressbar"`) em todo indicador novo.
- Operação longa que roda fora da requisição aparece na central de tarefas (`App\Domain\Tasks\BackgroundTasks`), com o
  progresso que o backend grava e o mesmo filtro de acesso por cliente.
- Componente novo de feedback entra no catálogo de `docs/feedback-visual.md` e na página `/dev/feedback` (só local).
- A tela nova chega com teste de Playwright ou Feature cobrindo carregando, sucesso e erro.

**Testes e qualidade**

- Toda funcionalidade nova ou portada chega com teste: unitário para regra de negócio, Feature para rotas e permissões,
  incluindo o caso de acesso negado.
- Antes de cada commit, devem passar: testes, Larastan (nível 6, sem baseline), PHP CS Fixer (PSR-12) e a cobertura
  mínima do CI. Nunca desligue uma checagem, rebaixe um nível ou adicione exceção para fazer o CI passar.
- Commits pequenos, com mensagem que explica o que e por quê. Um assunto por commit.

## Ao começar

1. Leia o `COORDENACAO.md` inteiro antes de qualquer outra coisa: o **Estado atual**, o que está **Em andamento**, as
   **Perguntas abertas** e as últimas entradas do **Diário**.
2. Rode `git status`. Se houver arquivos alterados que não são seus, **não commite, não reverta e não formate esses
   arquivos**. Eles são de outro agente ou da pessoa. Registre o que viu no Diário.
3. Não trabalhe em uma área ou arquivo que esteja listado em **Em andamento** por outro agente. Se precisar mexer,
   pergunte à pessoa pelo chat.

## Antes de mexer no código

4. **Reivindique a tarefa.** Acrescente uma linha em **Em andamento**: quem é você, quando começou, a branch, a área ou
   os arquivos e o objetivo.
5. Commite só o `COORDENACAO.md` com essa linha (`git add COORDENACAO.md`) e faça push, se houver remoto. Assim outro
   agente vê a reivindicação antes de começar o mesmo trabalho.
6. Trabalhe numa branch sua (`claude/<tarefa>`, `codex/<tarefa>`) ou num worktree separado, nunca direto na `main`.

## Ao parar (terminando ou não)

7. Escreva uma entrada no topo do **Diário**:
   - o que foi feito;
   - onde parou;
   - o próximo passo;
   - o que foi testado e o resultado;
   - commits e branch;
   - o que ficou pendente.

   Escreva para outra IA que nunca viu esta conversa.
8. Atualize a sua linha em **Em andamento**: remova-a se terminou ou descreva o ponto de parada se vai continuar.
   Atualize o **Estado atual** se a etapa mudou.
9. Dúvidas que só a pessoa pode responder vão para **Perguntas abertas**, com quem perguntou e a data.
10. Commite o `COORDENACAO.md` junto com o último commit do trabalho ou logo depois.

## Sempre

- Só acrescente ou edite as suas entradas. Nunca apague ou reescreva o que outro agente escreveu.
- Datas no formato `AAAA-MM-DD HH:MM`, horário de Brasília (`-03:00`).
- Nomes de agente consistentes: `Claude Code`, `Codex`, `Gemini` etc. Se houver mais de uma sessão da mesma IA,
  acrescente algo que diferencie, como a branch.
- Quando o Diário passar de 30 entradas, mova as mais antigas para `docs/coordenacao/AAAA-MM.md`, sem alterar o texto.
- Nunca escreva segredos (senhas, tokens, chaves, conteúdo do `.env`) no `COORDENACAO.md`.
