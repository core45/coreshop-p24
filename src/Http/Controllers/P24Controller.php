<?php

declare(strict_types=1);

namespace Core45\P24\Http\Controllers;

use App\Models\Order;
use Core45\P24\Services\P24Client;
use Core45\Payments\Actions\MarkOrderAsPaid;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class P24Controller extends Controller
{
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

        return response(200);
    }
}
