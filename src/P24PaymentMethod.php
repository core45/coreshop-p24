<?php

declare(strict_types=1);

namespace Core45\P24;

use App\Models\Currency;
use App\Models\Order;
use Core45\P24\Services\P24Client;
use Core45\Payments\AbstractPaymentMethod;
use Core45\Payments\Contracts\ProcessablePaymentMethodInterface;
use Core45\Payments\Enums\PaymentMethodId;
use Core45\Payments\Support\OrderReturnReference;
use Illuminate\Http\RedirectResponse;

/**
 * Przelewy24 payment method.
 *
 * Polish online payment gateway supporting bank transfers,
 * credit cards, and other payment methods through P24.
 *
 * By default, P24 only supports PLN. Multi-currency can be enabled
 * via config('p24.allow_multi_currency').
 */
final class P24PaymentMethod extends AbstractPaymentMethod implements ProcessablePaymentMethodInterface
{
    public function getId(): int
    {
        return PaymentMethodId::P24->value;
    }

    public function getName(): string
    {
        return 'Przelewy24';
    }

    public function getRemarks(): string
    {
        return __('Pay on-line');
    }

    public function isOnline(): bool
    {
        return true;
    }

    public function requiresExternalRedirect(): bool
    {
        return true;
    }

    /**
     * P24 supports PLN by default, all currencies if multi-currency enabled.
     */
    public function supportsCurrency(Currency $currency): bool
    {
        // If multi-currency is enabled, support all currencies
        if (config('p24.allow_multi_currency', false)) {
            return true;
        }

        // Otherwise, only PLN is supported
        return $currency->code === 'PLN';
    }

    public function processPayment(Order $order): RedirectResponse
    {
        try {
            $payment = new P24Client;
            $payment->setAmount($order->total)
                ->setSessionId($order->uuid)
                ->setClientEmail($order->contact_email)
                ->setClientName($order->first_name.' '.$order->family_name)
                ->setDescription('Order no. '.$order->uuid)
                // Carries the order reference through the customer's browser return so a
                // lost session (bank app, BLIK on another device, expired cookie) still
                // lands on the checkout success page instead of the homepage.
                ->setUrlReturn(OrderReturnReference::appendTo(
                    url('').(string) config('p24.url_return'),
                    $order,
                ));

            // P24 generates its own session ID - we must use it for webhook verification
            $order->session_id = $payment->getSessionId();
            $order->save();

            $this->storeOrderSessionId($order);

            $p24Transaction = $payment->registerTransaction();

            return new RedirectResponse($payment->getP24TransactionPanelUrl($p24Transaction->data->token));
        } catch (\Exception $e) {
            return $this->handleError($e, 'P24PaymentMethod->processPayment', $order);
        }
    }
}
