# Gateway de pagamento: API de cobranças

Base: `GATEWAY_URL`. Autenticação: `Authorization: Bearer GATEWAY_KEY`.

## POST /charges

Cria uma cobrança no cartão salvo do cliente.

Corpo:

```json
{ "amount": 5000, "currency": "BRL", "customer": "cus_123", "reference": "pedido 42" }
```

Header opcional `Idempotency-Key`: repetir a requisição com a mesma
chave, em até 24 horas, devolve a resposta da primeira em vez de criar
outra cobrança. Uma chave reusada com um corpo diferente devolve `422`.

Respostas:

- `201`: cobrança criada. Corpo: `{ "id": "ch_...", "status": "succeeded" }`.
- `402`: cartão recusado. Não adianta repetir.
- `409`: outra requisição com a mesma chave ainda está em andamento.
- `422`: corpo inválido.
- `429`: limite de requisições; respeite o `Retry-After`.
- `5xx`: erro do gateway. Com `Idempotency-Key`, a mesma chave devolve
  o mesmo erro durante 24 horas.
