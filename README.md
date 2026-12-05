# WP CRM Webhook Sync â€” IntegraÃ§Ã£o AssÃ­ncrona & REST API

Plugin WordPress para envio assÃ­ncrono de leads e eventos para sistemas externos com fila persistente em MySQL (`wp_wpcws_webhook_jobs`), *backoff* exponencial, reenvio manual, assinatura HMAC-SHA256 e endpoint REST `POST /wp-json/suite/v1/leads`.

## Funcionalidades Principais

- **Fila Persistente em MySQL:** Regista estado, tentativas, `next_retry_at` e Ãºltimo erro sem bloquear o utilizador.
- **SeguranÃ§a & IdempotÃªncia:** Envia cabeÃ§alhos `X-Suite-Signature`, `X-Suite-Timestamp` e `Idempotency-Key`.
- **REST API:** Endpoint `POST /wp-json/suite/v1/leads` autenticado por capacidade `edit_posts` ou cabeÃ§alho `X-Suite-Api-Key`.
