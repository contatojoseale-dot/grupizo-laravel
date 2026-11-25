---
name: grupizo-i18n
description: Mantenha coerência entre os catálogos de português brasileiro, inglês e espanhol da Grupizo.
---

# Idiomas

Use `app/Domain/I18n`, `lang/pt_BR`, `lang/en_US`, `lang/es_ES` e `tests/Unit/LocaleCatalogueParityTest.php`. Reuse chaves e preserve parâmetros e fallback. Valide texto no Blade e no JavaScript, incluindo formatos de datas e tamanhos de rótulos em telas estreitas.
