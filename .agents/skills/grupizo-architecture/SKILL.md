---
name: grupizo-architecture
description: Mapeie arquitetura e limites de domínio da Grupizo Laravel. Use para mudanças de HTTP, CLI, workers, MCP ou integração entre módulos.
---

# architecture

Comece em `docs/plano-de-migracao.md` e `routes/`; siga o ponto de entrada até `app/Domain/` e o teste correspondente. Prefira extrair regras reaproveitadas para o domínio, com autorização na fronteira e isolamento de conta em toda consulta. Não trate a base PHP legada como referência de implementação. Preserve contratos que já têm consumidores ou explicite a migração.
