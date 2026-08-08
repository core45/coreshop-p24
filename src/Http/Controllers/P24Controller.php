<?php

declare(strict_types=1);

namespace Core45\P24\Http\Controllers;

use App\Models\Order;
use Core45\P24\Services\P24Client;
use Core45\Payments\Actions\MarkOrderAsPaid;
use Illuminate\Http\Request;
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

    public function status(Request $request)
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
            // See the P24 line in docs/plans/payment-packages/IMPLEMENTATION-STATUS.md.
            Log::warning('P24 status: signature verification failed', [
                'session_id' => $request->input('sessionId'),
            ]);

            return response('', 401);
        }

        $order = Order::whereUuid($request->sessionId)->firstOrFail();

        // Gateway bookkeeping is written before the confirmation call, because
        // confirmTransaction() needs payment_gateway_order_id to identify the
        // transaction. This happens on the rejected path too, as it always has.
        $order->payment_gateway_name = 'Przelewy24';
        $order->payment_gateway_order_id = $request->orderId;
        $order->payment_gateway_method_id = $request->methodId;
        $order->payment_gateway_statement = $request->statement;
        $order->save();

        // Resolved through the container rather than instantiated directly so the
        // gateway call can be substituted in tests. P24 talks to Przelewy24 over raw
        // curl, so there is no HTTP-client fake to reach for.
        $transaction = app(P24Client::class);

        $transaction->setAmount((int) $order->total)
            ->setSessionId((string) $order->uuid)
            ->setClientEmail((string) $order->contact_email)
            ->setClientName($order->first_name.' '.$order->family_name);

        // Cast is required: payment_gateway_order_id is a string column, but it was
        // assigned from the request's integer orderId a few lines above and has not
        // been round-tripped through the database yet, so in this request it still
        // holds an int. P24Client declares strict types.
        $confirmation = $transaction->confirmTransaction((string) $order->payment_gateway_order_id);

        if (($confirmation->data->status ?? null) === 'success') {
            // Stock deduction, order status and the payment-received notifications all
            // live in this one action now, shared with every other gateway. It is
            // idempotent, so a replayed P24 callback no longer double-deducts stock.
            app(MarkOrderAsPaid::class)->handle($order, 'Przelewy24', [
                'payment_gateway_order_id' => $request->orderId,
                'payment_gateway_method_id' => $request->methodId,
                'payment_gateway_statement' => $request->statement,
            ]);
        }

        // `response(200)` put the digits "200" in the body and left the status at the
        // default 200. Harmless to P24, which only reads the status, but it was not
        // saying what it looked like it said.
        return response('', 200);
    }
}
