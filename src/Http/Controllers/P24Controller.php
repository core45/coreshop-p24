<?php

declare(strict_types=1);

namespace Core45\P24\Http\Controllers;

use App\Models\Order;
use Core45\P24\Services\P24Client;
use Core45\Payments\Actions\MarkOrderAsPaid;
use Core45\Payments\Enums\PaymentMethodId;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;

class P24Controller extends Controller
{
    /**
     * Verify the notification's `sign` against the shop's CRC key.
     *
     * The route demanded `sign` and then never looked at it, so the endpoint — which
     * carries no middleware, correctly, because it is a server-to-server webhook — was
     * open to anyone who knew an order UUID. That let an attacker overwrite an order's
     * `payment_gateway_*` bookkeeping and force an outbound Przelewy24 call per request.
     * `paid` itself stayed behind `confirmTransaction()`, but the write was step one of
     * a chain that ended in arbitrary orders being marked paid.
     *
     * Przelewy24 signs the notification as sha384 over a JSON object holding exactly the
     * keys below, in this order, with the CRC key last. Key order is part of the
     * contract because the hash is over the serialised JSON, not over the values.
     *
     * Fails closed when no CRC key is configured — the route registers whether or not
     * P24 is set up, so an unconfigured shop must reject rather than accept.
     */
    private function signatureIsValid(Request $request): bool
    {
        $crc = (string) config('p24.crc', '');
        $presented = (string) $request->input('sign', '');

        if ($crc === '' || $presented === '') {
            return false;
        }

        $expected = hash('sha384', (string) json_encode([
            'merchantId' => (int) $request->input('merchantId'),
            'posId' => (int) $request->input('posId'),
            'sessionId' => (string) $request->input('sessionId'),
            'amount' => (int) $request->input('amount'),
            'originAmount' => (int) $request->input('originAmount'),
            'currency' => (string) $request->input('currency'),
            'orderId' => (int) $request->input('orderId'),
            'methodId' => (int) $request->input('methodId'),
            'statement' => (string) $request->input('statement'),
            'crc' => $crc,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return hash_equals($expected, $presented);
    }

    /**
     * Which part of a signed notification disagrees with this shop's P24 account or with
     * what the order registered, or null when it all matches.
     *
     * The sign only proves the notification came from someone holding the CRC key; it says
     * nothing about which merchant, POS, amount or currency the payment was for. The amount
     * and currency are compared with what processPayment() registered: the order total and
     * the configured P24 currency (P24Client always sends config('p24.currency')).
     */
    private function notificationMismatch(Request $request, Order $order): ?string
    {
        return match (true) {
            (int) $request->input('merchantId') !== (int) config('p24.merchantId') => 'merchantId',
            (int) $request->input('posId') !== (int) config('p24.posId') => 'posId',
            (int) $request->input('amount') !== (int) $order->total => 'amount',
            (string) $request->input('currency') !== (string) config('p24.currency') => 'currency',
            default => null,
        };
    }

    public function status(Request $request): Response
    {
        $request->validate([
            'merchantId' => 'required|integer',
            'posId' => 'required|integer',
            'sessionId' => 'required|string',
            'amount' => 'required|integer',
            'originAmount' => 'required|integer',
            'currency' => 'required|string',
            'orderId' => 'required|integer',
            'methodId' => 'required|integer',
            'statement' => 'required|string',
            'sign' => 'required|string',
        ]);

        if (!$this->signatureIsValid($request)) {
            // Logged distinctively because this is the one check that can fail for a
            // benign reason: if Przelewy24's field set or value types differ from what
            // signatureIsValid() reconstructs, every real notification is rejected and
            // P24 payments stop confirming. That failure has to be greppable in minutes.
            // Not yet verified against a live P24 sandbox notification.
            Log::warning('P24 status: signature verification failed', [
                'session_id' => $request->input('sessionId'),
            ]);

            return response('', 401);
        }

        $order = Order::whereUuid($request->sessionId)->firstOrFail();

        // Nothing below writes to the order until Przelewy24 has confirmed the payment.
        // Previously the gateway bookkeeping was saved first, on the rejected path too, so
        // a correctly signed notification for the wrong order, merchant or amount still
        // overwrote that order's payment_gateway_* columns.
        if ((int) $order->payment_method_id !== PaymentMethodId::P24->value) {
            Log::warning('P24 status: notification for an order not paid with Przelewy24', [
                'order_id' => $order->id,
                'payment_method_id' => $order->payment_method_id,
            ]);

            return response('', 422);
        }

        // A replay, or P24 retrying after a slow response. Answered with 200 so P24 stops
        // retrying; no verify call and no write. MarkOrderAsPaid's lock still covers two
        // notifications racing past this check together.
        if ($order->paid) {
            return response('', 200);
        }

        $mismatch = $this->notificationMismatch($request, $order);

        if ($mismatch !== null) {
            Log::warning('P24 status: notification does not match this shop or order', [
                'order_id' => $order->id,
                'mismatch' => $mismatch,
            ]);

            return response('', 422);
        }

        // Resolved through the container rather than instantiated directly so the
        // gateway call can be substituted in tests. P24 talks to Przelewy24 over raw
        // curl, so there is no HTTP-client fake to reach for.
        $transaction = app(P24Client::class);

        $transaction->setAmount((int) $order->total)
            ->setSessionId((string) $order->uuid)
            ->setClientEmail((string) $order->contact_email)
            ->setClientName($order->first_name.' '.$order->family_name);

        // The transaction is identified by the notification's own orderId: nothing has to
        // be saved on the order first. P24Client declares strict types, hence the cast.
        $confirmation = $transaction->confirmTransaction((string) $request->orderId);

        if (($confirmation->data->status ?? null) !== 'success') {
            Log::warning('P24 status: transaction verify did not succeed', [
                'order_id' => $order->id,
            ]);

            return response('', 200);
        }

        // The gateway bookkeeping, stock deduction, order status and the payment-received
        // notifications are all written here, under MarkOrderAsPaid's row lock, shared with
        // every other gateway. It is idempotent, so a replayed callback is a no-op.
        app(MarkOrderAsPaid::class)->handle($order, 'Przelewy24', [
            'payment_gateway_order_id' => $request->orderId,
            'payment_gateway_method_id' => $request->methodId,
            'payment_gateway_statement' => $request->statement,
        ]);

        // `response(200)` put the digits "200" in the body and left the status at the
        // default 200. Harmless to P24, which only reads the status, but it was not
        // saying what it looked like it said.
        return response('', 200);
    }
}
