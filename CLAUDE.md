@AGENTS.md

Abra as skills Grupizo em `.agents/skills/` quando aplicáveis; a lista e a configuração local estão em `docs/development/skills-catalog.md`. Não duplique seus arquivos em `.claude/skills`.

## Feedback visual: regras permanentes

Valem para toda mudança de interface. O catálogo dos componentes está em [docs/feedback-visual.md](docs/feedback-visual.md)
e a versão para todas as IAs, no `AGENTS.md` (seção "Feedback visual obrigatório").

1. Toda nova funcionalidade assíncrona tem feedback visual: espera, resultado e falha visíveis na tela.
2. Componentes existentes são reutilizados (`GrupizoFeedback`, `GrupizoToast`, `x-feedback.*`, `data-busy-label`,
   central de tarefas). Antes de criar um, procure no catálogo.
3. Nenhuma porcentagem de progresso é fictícia: só dado medido (bytes enviados ou contagem do backend). Sem dado,
   indicador indeterminado; nunca temporizador nem espera artificial.
4. Toda operação trata carregamento, sucesso e erro, incluindo prazo esgotado e falta de conexão, com teste.
5. Nenhum componente cria estilo ou `@keyframes` de carregamento próprio sem justificativa escrita no código; use os
   de `public/assets/css/components/feedback.css`.
6. Toda implementação respeita o design system: tokens de movimento, cores e tamanhos de `feedback.css`, temas `dark`
   e `sky`, `prefers-reduced-motion` e ARIA.
