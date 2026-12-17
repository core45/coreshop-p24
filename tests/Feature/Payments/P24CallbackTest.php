<?php

declare(strict_types=1);

namespace Tests\Feature\Payments;

use App\Enums\OrderStatus;
use App\Jobs\OrderPaymentReceivedAdminNotifyJob;
use App\Jobs\OrderPaymentReceivedUserNotifyJob;
use App\Models\Order;
use App\Models\Product;
use Core45\P24\Services\P24Client;
use Illuminate\Support\Facades\Bus;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Characterization test for the Przelewy24 status callback
 * (POST /api/p24/status -> P24Controller::status).
 *
 * No test covered this endpoint before Phase 0. It moves money and stock, so it gets
 * a regression net before Phase 1 refactors it onto MarkOrderAsPaid.
 *
 * P24 talks to Przelewy24 over raw curl rather than Laravel's HTTP client, so the
 * gateway call is substituted by binding a double for the P24 service. Phase 0 changed
 * P24Controller from `new P24` to `app(P24::class)` for exactly this reason.
 *
 * Host-run, like the rest of the Coreshop payment package tests: this file replaces the
 * host's tests/Feature/Payments/P24CallbackTest.php once the host runs a coreshop-p24 with
 * the pre-write checks (merchant/POS, amount/currency, P24 orders only, already paid).
 */
final class P24CallbackTest extends PaymentCallbackTestCase
{
    private const CRC_KEY = 'p24-crc-key';

    private const MERCHANT_ID = 12345;

    private const P24_METHOD_ID = 1;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('p24.crc', self::CRC_KEY);
        config()->set('p24.merchantId', self::MERCHANT_ID);
        config()->set('p24.posId', self::MERCHANT_ID);
        config()->set('p24.currency', 'PLN');
    }

    /**
     * The endpoint demanded `sign` and never compared it, so anyone who knew an order
     * UUID could overwrite that order's gateway bookkeeping and force an outbound
     * Przelewy24 call. It carries no middleware — correctly, it is a server-to-server
     * webhook — so the signature is the only thing authenticating the caller.
     */
    public function test_a_callback_with_a_bad_signature_is_rejected(): void
    {
        Bus::fake();

        $product = $this->makeProduct(stockQty: 100, reserved: 2);
        $order = $this->makeP24Order($product, quantity: 2);

        $payload = $this->callbackPayload($order->uuid);
        $payload['sign'] = str_repeat('a', 96);

        $this->post(route('p24.status'), $payload)->assertUnauthorized();

        $order->refresh();
        $this->assertFalse((bool) $order->paid);
        $this->assertNull($order->payment_gateway_order_id, 'No bookkeeping may be written by an unsigned caller');
    }

    /**
     * A shop that ships the package but never configures P24 must reject everything —
     * the route registers regardless of configuration.
     */
    public function test_callbacks_are_rejected_when_no_crc_key_is_configured(): void
    {
        Bus::fake();

        $product = $this->makeProduct(stockQty: 100, reserved: 2);
        $order = $this->makeP24Order($product, quantity: 2);
        $payload = $this->callbackPayload($order->uuid);

        config()->set('p24.crc', null);

        $this->post(route('p24.status'), $payload)->assertUnauthorized();

        $this->assertFalse((bool) $order->refresh()->paid);
    }

    public function test_successful_callback_marks_order_paid_and_deducts_stock(): void
    {
        Bus::fake();

        $product = $this->makeProduct(stockQty: 100, reserved: 2);
        $order = $this->makeP24Order($product, quantity: 2);

        $this->fakeP24Confirmation('success');

        $response = $this->post(route('p24.status'), $this->callbackPayload($order->uuid));

        $response->assertOk();

        $order->refresh();
        $this->assertTrue($order->paid);
        $this->assertNotNull($order->stock_confirmed_at);
        $this->assertSame('Przelewy24', $order->payment_gateway_name);
        $this->assertSame('987654', $order->payment_gateway_order_id);
        $this->assertSame('123', $order->payment_gateway_method_id);
        $this->assertSame('P24 STATEMENT', $order->payment_gateway_statement);

        // deductStock() both decrements stock_qty and releases the held reservation.
        $product->refresh();
        $this->assertSame(98, $product->stock_qty);
        $this->assertSame(0, $product->reserved_stock);

        Bus::assertDispatched(OrderPaymentReceivedUserNotifyJob::class);
        Bus::assertDispatched(OrderPaymentReceivedAdminNotifyJob::class);
    }

    public function test_non_success_gateway_response_leaves_the_order_unpaid(): void
    {
        Bus::fake();

        $product = $this->makeProduct(stockQty: 100, reserved: 2);
        $order = $this->makeP24Order($product, quantity: 2);

        $this->fakeP24Confirmation('rejected');

        $this->post(route('p24.status'), $this->callbackPayload($order->uuid))->assertOk();

        $order->refresh();
        $this->assertFalse($order->paid);
        $this->assertNull($order->stock_confirmed_at);

        // Nothing is written before Przelewy24 confirms the payment.
        $this->assertNull($order->payment_gateway_name);
        $this->assertNull($order->payment_gateway_order_id);

        // Stock is neither deducted nor released on this path.
        $product->refresh();
        $this->assertSame(100, $product->stock_qty);
        $this->assertSame(2, $product->reserved_stock);

        Bus::assertNotDispatched(OrderPaymentReceivedUserNotifyJob::class);
        Bus::assertNotDispatched(OrderPaymentReceivedAdminNotifyJob::class);
    }

    /**
     * BEHAVIOUR CHANGED IN PHASE 1 §4.3(b), deliberately.
     *
     * This test previously asserted the bug: P24Controller had no idempotency guard, so
     * a replayed callback deducted stock twice (100 - 2 - 2 = 96) and sent both
     * notifications twice. Routing through MarkOrderAsPaid, which returns early on an
     * already-paid order, makes a replay a no-op.
     */
    public function test_replayed_callback_is_now_idempotent(): void
    {
        Bus::fake();

        $product = $this->makeProduct(stockQty: 100, reserved: 2);
        $order = $this->makeP24Order($product, quantity: 2);

        $this->fakeP24Confirmation('success');

        $this->post(route('p24.status'), $this->callbackPayload($order->uuid))->assertOk();
        $this->post(route('p24.status'), $this->callbackPayload($order->uuid))->assertOk();

        $product->refresh();
        $this->assertSame(98, $product->stock_qty, 'Deducted once: 100 - 2');

        Bus::assertDispatchedTimes(OrderPaymentReceivedUserNotifyJob::class, 1);
        Bus::assertDispatchedTimes(OrderPaymentReceivedAdminNotifyJob::class, 1);
    }

    public function test_unknown_order_reference_returns_404(): void
    {
        $this->fakeP24Confirmation('success');

        $this->post(route('p24.status'), $this->callbackPayload('NO-SUCH-ORDER'))
            ->assertNotFound();
    }

    /**
     * Virtual-only orders are the one case where status_id moves, and it is
     * OrderObserver::markVirtualOrderAsCompleted() that moves it, not the callback.
     */
    public function test_all_virtual_order_is_completed_by_the_observer(): void
    {
        Bus::fake();

        $product = Product::factory()
            ->withTax($this->tax)
            ->withUnit($this->unit)
            ->virtual()
            ->create();

        $order = $this->makeP24Order($product, quantity: 1);
        $order->allItems()->update(['is_virtual' => true]);

        $this->fakeP24Confirmation('success');

        $this->post(route('p24.status'), $this->callbackPayload($order->uuid))->assertOk();

        $order->refresh();
        $this->assertTrue($order->paid);
        $this->assertSame(OrderStatus::COMPLETED, $order->status_id);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function mismatchedNotifications(): array
    {
        return [
            'another merchant' => [['merchantId' => 99999]],
            'another POS' => [['posId' => 99999]],
            'another amount' => [['amount' => 100, 'originAmount' => 100]],
            'another currency' => [['currency' => 'EUR']],
        ];
    }

    /**
     * A correctly signed notification is still refused when it is for another P24 account,
     * or for an amount or currency the order did not register. Nothing is written and
     * Przelewy24 is not called.
     *
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('mismatchedNotifications')]
    public function test_a_signed_notification_that_does_not_match_is_refused_before_any_write(array $overrides): void
    {
        Bus::fake();

        $product = $this->makeProduct(stockQty: 100, reserved: 2);
        $order = $this->makeP24Order($product, quantity: 2);

        $this->expectNoP24Verify();

        $this->post(route('p24.status'), $this->callbackPayload($order->uuid, $overrides))->assertUnprocessable();

        $this->assertUntouched($order, $product);
    }

    public function test_a_notification_for_an_order_not_paid_with_p24_is_refused_before_any_write(): void
    {
        Bus::fake();

        $product = $this->makeProduct(stockQty: 100, reserved: 2);
        $order = $this->makeUnpaidOrder($product, quantity: 2, attributes: ['payment_method_id' => 3, 'payment_gateway_name' => null]);

        $this->expectNoP24Verify();

        $this->post(route('p24.status'), $this->callbackPayload($order->uuid))->assertUnprocessable();

        $this->assertUntouched($order, $product);
    }

    /**
     * An already-paid order is answered 200 so P24 stops retrying, without calling
     * Przelewy24 and without overwriting the bookkeeping of the payment that was recorded.
     */
    public function test_a_notification_for_an_already_paid_order_is_acknowledged_without_any_write(): void
    {
        Bus::fake();

        $product = $this->makeProduct(stockQty: 100);
        $order = $this->makeP24Order($product, quantity: 2, attributes: [
            'paid' => true,
            'payment_gateway_name' => 'Przelewy24',
            'payment_gateway_order_id' => 'FIRST-PAYMENT',
            'stock_confirmed_at' => now(),
        ]);
        $updatedAt = $order->updated_at;

        $this->expectNoP24Verify();

        $this->post(route('p24.status'), $this->callbackPayload($order->uuid))->assertOk();

        $order->refresh();
        $this->assertSame('FIRST-PAYMENT', $order->payment_gateway_order_id);
        $this->assertEquals($updatedAt, $order->updated_at);
        $this->assertSame(100, $product->fresh()->stock_qty);
        Bus::assertNotDispatched(OrderPaymentReceivedUserNotifyJob::class);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeP24Order(Product $product, int $quantity, array $attributes = []): Order
    {
        return $this->makeUnpaidOrder($product, $quantity, array_merge(['payment_method_id' => self::P24_METHOD_ID, 'payment_gateway_name' => null], $attributes));
    }

    private function assertUntouched(Order $order, Product $product): void
    {
        $order->refresh();
        $this->assertFalse((bool) $order->paid);
        $this->assertNull($order->payment_gateway_name);
        $this->assertNull($order->payment_gateway_order_id);
        $this->assertNull($order->payment_gateway_method_id);
        $this->assertNull($order->payment_gateway_statement);
        $this->assertNull($order->stock_confirmed_at);

        $product->refresh();
        $this->assertSame(100, $product->stock_qty);
        $this->assertSame(2, $product->reserved_stock);

        Bus::assertNotDispatched(OrderPaymentReceivedUserNotifyJob::class);
    }

    private function expectNoP24Verify(): void
    {
        $this->instance(P24Client::class, Mockery::mock(P24Client::class, function (MockInterface $mock): void {
            $mock->shouldReceive('confirmTransaction')->never();
        }));
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function callbackPayload(string $sessionId, array $overrides = []): array
    {
        $payload = [
            'merchantId' => 12345,
            'posId' => 12345,
            'sessionId' => $sessionId,
            'amount' => 25000,
            'originAmount' => 25000,
            'currency' => 'PLN',
            'orderId' => 987654,
            'methodId' => 123,
            'statement' => 'P24 STATEMENT',
        ];
        $payload = array_merge($payload, $overrides);

        return $payload + ['sign' => $this->sign($payload)];
    }

    /**
     * The sha384 Przelewy24 sends as `sign`: the notification fields in order, with the
     * shop's CRC key appended last.
     *
     * @param  array<string, mixed>  $payload
     */
    private function sign(array $payload): string
    {
        return hash('sha384', (string) json_encode(
            $payload + ['crc' => config('p24.crc')],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ));
    }

    private function fakeP24Confirmation(string $status): void
    {
        $this->instance(P24Client::class, Mockery::mock(P24Client::class, function (MockInterface $mock) use ($status): void {
            $mock->shouldReceive('setAmount')->andReturnSelf();
            $mock->shouldReceive('setSessionId')->andReturnSelf();
            $mock->shouldReceive('setClientEmail')->andReturnSelf();
            $mock->shouldReceive('setClientName')->andReturnSelf();
            $mock->shouldReceive('confirmTransaction')->andReturn((object) [
                'data' => (object) ['status' => $status],
            ]);
        }));
    }
}
