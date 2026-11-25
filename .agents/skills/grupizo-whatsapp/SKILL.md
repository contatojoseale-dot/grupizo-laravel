---
name: grupizo-whatsapp
description: Trabalhe nas fronteiras de sessões, callbacks e conectores WhatsApp da Grupizo; use mocks e evite disparos reais.
---

# whatsapp

Siga `app/Domain/WhatsApp`, `app/Http/Controllers/WhatsApp/ConnectorCallbackController.php` e `tests/Feature/WhatsApp`. Verifique autenticação de callback, escopo da conta, repetição, reconexão e falhas temporárias. Nunca use QR, sessão ou número real em testes; reproduza eventos com fixtures e não faça chamadas reais ao conector sem autorização específica.
