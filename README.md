# core45/coreshop-p24

Przelewy24 (P24) payment gateway for Coreshop, payment method ID 1.

Redirects the customer to P24's hosted transaction panel and confirms payment via
P24's status webhook, which posts back to `POST /api/p24/status`.

## Currency

P24 only supports PLN by default. Set `P24_ALLOW_MULTI_CURRENCY=true` to accept all
currencies the shop supports.

## Webhook

`P24Controller::status()` validates the callback payload, records the gateway's
order/method/statement bookkeeping on the order (even on a rejected result), then
confirms the transaction with P24 directly. On a `success` result it hands off to the
shared `MarkOrderAsPaid` action, which is idempotent — a replayed callback is a no-op.

The route is registered unconditionally in `boot()`, never behind a config flag: with
`route:cache` in play, a flag flip would leave the webhook route missing entirely and
payments would initiate but never confirm. Whether the *method* is offered at checkout
is controlled separately via the registry's `active` flag.

It lives under `/api/` so it inherits the host's blanket `api/*` CSRF exemption
(`bootstrap/app.php`). `loadRoutesFrom()` also registers routes with no middleware
group of its own, so the route never reaches `ValidateCsrfToken` regardless.

## Configuration

`config/p24.php` supplies the defaults, all sourced from `P24_*` environment
variables. `P24_ENABLED` controls both `active` and `show_on_frontend` — matching the
host's previous default of active `false` but still shown on frontend.

Required for the gateway to function: `P24_CRC`, `P24_KEY`, `P24_MERCHANT_ID`,
`P24_POS_ID`, `P24_URL_RETURN`, `P24_URL_STATUS`. `P24_PRODUCTION` selects between the
sandbox and live P24 API.

## License

BSD-2-Clause. See `LICENSE`.
