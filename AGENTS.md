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

===

## Ferramentas de desenvolvimento e skills

- As regras Grupizo acima prevalecem sobre orientações geradas ou de terceiros.
- Consulte `docs/development/skills-catalog.md` e abra a skill específica da tarefa; não carregue todas indiscriminadamente. As skills Grupizo versionadas têm uma única fonte em `.agents/skills/`, também para Claude.
- Antes de adicionar arquivos ou dependências, procure uma implementação interna equivalente. Arquivos acima de ~250 linhas e funções acima de ~50 são sinais para revisão, não limites que permitam refatorações fora do escopo.
- Em UI, preserve o design system Blade/CSS, temas, mobile, teclado e estados reais de carregamento/erro. Animações devem comunicar o estado sem bloquear a operação, respeitando movimento reduzido.
- Laravel Boost e Playwright MCP são locais, optativos e para desenvolvimento. Não use banco, perfil de navegador, credenciais ou integrações reais em testes. Não execute scripts ou hooks de skills externas sem revisão e autorização adequada.
- Use a matriz do CI e os testes mais próximos da mudança. Não declare aprovação de um teste que não foi executado. `npm run duplication` é diagnóstico, não uma meta de duplicação zero.

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.4. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain—don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

=== tests rules ===

# Test Enforcement

- Add or update tests for behavior and logic changes when a test provides meaningful regression coverage.
- Pure copy, styling, and layout-only changes do not require new or updated tests.
- When test coverage applies, run the affected tests and ensure they pass.
- Test the changed behavior and its important failure modes, but do not add tests beyond them.
- Read the `testing-best-practices` skill before writing tests.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== phpunit/core rules ===

# PHPUnit

- This project uses PHPUnit. Create tests with `php artisan make:test --phpunit {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/phpunit` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

</laravel-boost-guidelines>
