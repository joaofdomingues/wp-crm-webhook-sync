# WP CRM Webhook Sync - Integracao Assincrona & REST API

Plugin WordPress para envio assincrono de leads e eventos para sistemas externos com fila persistente em MySQL (wp_wpcws_webhook_jobs), backoff exponencial, reenvio manual no painel, assinatura HMAC-SHA256 e endpoint REST POST /wp-json/suite/v1/leads.

## Funcionalidades Principais

- **Fila Persistente em MySQL:** Regista estado, tentativas, 
ext_retry_at e ultimo erro sem bloquear o utilizador.
- **Seguranca & Idempotencia:** Envia cabecalhos X-Suite-Signature, X-Suite-Timestamp e Idempotency-Key.
- **REST API:** Endpoint POST /wp-json/suite/v1/leads autenticado por capacidade edit_posts ou cabecalho X-Suite-Api-Key.

## Teste Rapido (REST API)

Endpoint: POST http://campetra-dev.local/wp-json/suite/v1/leads com cabecalho X-Suite-Api-Key: campetra_api_key_123 e payload JSON com name, email, area e message.
