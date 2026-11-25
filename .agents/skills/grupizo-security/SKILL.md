---
name: grupizo-security
description: Revise autenticação, autorização, proteção entre contas e credenciais ao trabalhar na Grupizo Laravel.
---

# security

Comece por `app/Domain/Auth`, `app/Http/Middleware` e os testes de segurança. Mantenha checks no servidor e valide casos negados e identidade de conta em HTTP, callbacks, workers e MCP. Separe dados de teste e produção; não registre tokens, sessões, dados pessoais ou conteúdo do .env. Investigue e demonstre controles via testes defensivos isolados.
