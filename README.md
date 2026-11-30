# core45/coreshop-p24

Przelewy24 (P24) payment gateway for Coreshop, payment method ID 1.

Redirects the customer to P24's hosted transaction panel and confirms payment via
P24's status webhook, which posts back to `POST /api/p24/status`.

The package is payment method ID 1 in `core45/coreshop-payments-core`. It has no refund
support (it does not implement the refundable interface), no failure webhook and no Filament
resource.

## Currency

P24 only supports PLN by default. Set `P24_ALLOW_MULTI_CURRENCY=true` to accept all
currencies the shop supports.

## Webhook

`POST /api/p24/status` (route name `p24.status`). Responses: a validation error response (`422` for JSON requests) for a payload that fails validation, `401` (empty body) for a wrong `sign` (a missing `sign` fails validation first) or when `P24_CRC` is unset, `404`
when no order has `uuid` equal to `sessionId`, and `200` with an empty body otherwise (also when
P24 does not confirm the transaction).

The `sign` is `sha384` over the JSON of `merchantId`, `posId`, `sessionId`, `amount`,
`originAmount`, `currency`, `orderId`, `methodId`, `statement` and the CRC key, in that order, with
`JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE`. A failed check is logged as
`P24 status: signature verification failed`. This format is not yet verified against a live P24
notification: if every real notification is rejected, look for that log line first.

P24 sends no failure notification. A customer who abandons the payment never produces a callback,
so the order stays unpaid; releasing it is up to the host (for example its stock-reservation
timeout).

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
sandbox and live P24 API. `P24_COUNTRY` (default `PL`) and `P24_CURRENCY` (default
`PLN`) are also sourced from config and sent on every transaction.

`P24_URL_RETURN` and `P24_URL_STATUS` are **paths, not full URLs** — `P24Client`
concatenates them onto `url('')` (`https://your-domain`), so a value like
`/checkout/return` becomes `https://your-domain/checkout/return`. Setting either to an
already-absolute URL produces a broken double-URL.

## Installation

```bash
composer require core45/coreshop-p24
php artisan vendor:publish --tag=p24-config   # only to override defaults
php artisan shield:generate                   # syncs panel permissions
php artisan filament:optimize-clear           # if this environment caches panel components
```

`shield:generate` has nothing P24-specific to generate yet — the package ships no
P24-specific Filament resource (`P24Plugin::register()`/`boot()` are both empty; see its
docblock). Run it anyway to keep panel permissions in sync generally.

```dotenv
P24_ENABLED=false
P24_PRODUCTION=false
P24_CRC=
P24_KEY=
P24_MERCHANT_ID=
P24_POS_ID=
P24_COUNTRY=PL
P24_CURRENCY=PLN
P24_ALLOW_MULTI_CURRENCY=false
P24_URL_RETURN=
P24_URL_STATUS=/api/p24/status
```

`P24_URL_STATUS` can be filled in as shown — the route is fixed and registered
unconditionally. `P24_URL_RETURN` may stay unset or empty: `p24.url_return` then defaults
to `/payment/success`. An explicit value **must** point at the checkout success page too
(`front.checkout.payment.success`) —
`P24PaymentMethod::processPayment()` appends an `OrderReturnReference` (order uuid +
signature) to it via `P24Client::setUrlReturn()`, and the checkout success controller
uses that reference to find the order when the customer's session was lost (bank app,
BLIK on another device, expired cookie). Pointing `P24_URL_RETURN` anywhere else drops
the reference on the floor and reproduces that bug.

`P24_ENABLED` is read twice with two different defaults (`config/p24.php:18-19`):
`env('P24_ENABLED', false)` for `active`, `env('P24_ENABLED', true)` for
`show_on_frontend`. Leaving the var **unset** therefore resolves to `active=false`,
`show_on_frontend=true`; setting it explicitly — to `false`, as in the template above,
or to `true` — resolves both keys to that same value instead.

### Verifying the install

- `php artisan route:list --path=p24` shows `p24.status` (`POST /api/p24/status`).
- P24 appears in the Filament payment-methods overview page (shipped by
  `core45/coreshop-payments-core`), which lists every method returned by
  `PaymentMethodRegistry::all()`.
- With `P24_CRC` unset, a callback to `p24.status` fails closed with `401`
  (`P24Controller::signatureIsValid()`, covered by
  `test_callbacks_are_rejected_when_no_crc_key_is_configured`).
- With `P24_CRC`, `P24_KEY`, `P24_MERCHANT_ID` or `P24_POS_ID` missing, the first
  payment attempt throws `Missing P24 configuration.` from `P24Client::__construct()`.

## Merchant panel setup

Host duty: the host must supply `App\Models\Order` and `core45/coreshop-payments-core`.

Unlike gateways with a panel-configured webhook, P24 does not need `P24_URL_STATUS`
registered anywhere in the panel — `P24Client::registerTransaction()` sends it as
`urlStatus` on every `transaction/register` call.

| Panel label (from `config/p24.php` comments) | `.env` variable |
|---|---|
| Klucz do CRC | `P24_CRC` |
| Klucz do raportów | `P24_KEY` |
| Account name | `P24_MERCHANT_ID` |
| POS ID (usually the same as merchantId) | `P24_POS_ID` |

`P24_PRODUCTION` picks the API host used by `P24Client`:

| | Sandbox (default) | Production |
|---|---|---|
| API | `https://sandbox.przelewy24.pl/api/v1` | `https://secure.przelewy24.pl/api/v1` |
| Transaction panel | `https://sandbox.przelewy24.pl/trnRequest/` | `https://secure.przelewy24.pl/trnRequest/` |

**Confirm in the current panel:** whether sandbox and production credentials are
separate, and the exact navigation path to the CRC/report keys and
account/POS IDs. Only the field *labels* are verified here (from the config comments),
not the panel's current menu structure.

## License

BSD-2-Clause. See `LICENSE`.
