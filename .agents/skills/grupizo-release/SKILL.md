---
name: grupizo-release
description: Prepare uma versão revisável da Grupizo Laravel sem publicar por conta própria.
---

# release

Leia `.github/workflows/ci.yml`, `compose.yaml`, `compose.vps.yaml`, AGENTS.md e a etapa de corte de `docs/plano-de-migracao.md`. Registre ref, imagem quando houver, verificações e compatibilidade de schema; separe certificação, release e deploy. Nenhum teste deve usar banco operacional e nenhuma publicação, migration ou rollback pode ser presumida.
