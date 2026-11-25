---
name: grupizo-installer
description: Trabalhe nos pontos de bootstrap e configuração inicial já existentes na Grupizo Laravel.
---

# installer

Inspecione `app/Console/Commands/CreateInstallationOwnerCommand.php`, `app/Domain/Installation`, `app/Domain/Accounts/InstallationPolicy.php` e `compose.yaml`. Separe titular, configuração e integração externa; teste papel e idempotência com conexão temporária. Não presuma que existe instalador web completo nesta base e não introduza mudanças de produção.
