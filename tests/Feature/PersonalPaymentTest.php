<?php

declare(strict_types=1);

namespace Plugins\G7plus\Paypal\Tests\Feature;

use App\Extension\HookListenerRegistrar;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Modules\Sirsoft\Ecommerce\Contracts\Payment\PersonalPaymentLookup;
use Modules\Sirsoft\Ecommerce\Database\Factories\PersonalPaymentFactory;
use Modules\Sirsoft\Ecommerce\Database\Factories\PersonalPaymentTransactionFactory;
use Modules\Sirsoft\Ecommerce\Enums\PersonalPaymentStatusEnum;
use Modules\Sirsoft\Ecommerce\Enums\PersonalPaymentTransactionStatusEnum;
use Modules\Sirsoft\Ecommerce\Models\PersonalPayment;
use Modules\Sirsoft\Ecommerce\Models\PersonalPaymentTransaction;
use Modules\Sirsoft\Ecommerce\Services\PersonalPaymentRefundService;
use Modules\Sirsoft\Ecommerce\Support\PersonalPaymentReturnTicket;
use Plugins\G7plus\Paypal\Listeners\PersonalPaymentListener;
use Plugins\G7plus\Paypal\Tests\Concerns\CreatesPaypalOrders;
use Plugins\G7plus\Paypal\Tests\PluginTestCase;

/**
 * 개인결제(결제 링크) — PayPal 주문 생성, 복귀 승인, 취소, 환불, 웹훅.
 *
 * 승인·환불은 이커머스의 실제 흐름(`PersonalPaymentCallback`·`PersonalPaymentRefundService`)을 거친다.
 */
class PersonalPaymentTest extends PluginTestCase
{
    use CreatesPaypalOrders;

    private const CHECKOUT = '/api/plugins/g7plus-paypal/payment/checkout';

    private const API = 'api-m.sandbox.paypal.com/v2/';

    protected function setUp(): void
    {
        if (! interface_exists(PersonalPaymentLookup::class)) {
            $this->markTestSkipped('개인결제는 이커머스 1.5.0 부터 있습니다.');
        }

        parent::setUp();
        $this->usePaypalSettings();

        HookListenerRegistrar::clear();
        HookListenerRegistrar::register(PersonalPaymentListener::class, 'g7plus-paypal');
    }

    /**
     * PayPal 로 결제를 시작한 USD 개인결제($5.00)를 만듭니다.
     *
     * @param  array<string, mixed>  $payment  개인결제 덮어쓸 속성
     * @param  array<string, mixed>  $transaction  시도 덮어쓸 속성
     * @return array{0: PersonalPayment, 1: PersonalPaymentTransaction} 개인결제와 시도
     */
    private function makePersonalPayment(array $payment = [], array $transaction = []): array
    {
        $personal = PersonalPaymentFactory::new()->create(array_merge(['amount' => 5, 'currency' => 'USD', 'title' => 'Extra shipping'], $payment));
        $attempt = PersonalPaymentTransactionFactory::new()->create(array_merge([
            'personal_payment_id' => $personal->id,
            'payment_method' => 'paypal',
            'pg_provider' => 'paypal',
            'amount' => 5,
            'pg_amount' => 5,
        ], $transaction));

        return [$personal, $attempt];
    }

    /**
     * 결제완료된 개인결제를 만듭니다.
     *
     * @param  string  $captureId  캡처 ID
     * @return array{0: PersonalPayment, 1: PersonalPaymentTransaction} 개인결제와 거래
     */
    private function makePaid(string $captureId): array
    {
        return $this->makePersonalPayment(
            ['status' => PersonalPaymentStatusEnum::PAID, 'paid_amount' => 5, 'paid_at' => now()],
            ['status' => PersonalPaymentTransactionStatusEnum::PAID, 'transaction_id' => $captureId, 'paid_at' => now()],
        );
    }

    /**
     * PayPal 주문 응답을 만듭니다.
     *
     * @param  string  $id  PayPal 주문 ID
     * @param  string  $customId  custom_id
     * @param  string|null  $captureStatus  캡처 상태 (null 이면 승인만 된 주문)
     * @param  string  $captured  캡처 금액
     * @return array<string, mixed> 응답
     */
    private function paypalOrder(string $id, string $customId, ?string $captureStatus = null, string $captured = '5.00'): array
    {
        $unit = ['custom_id' => $customId, 'amount' => ['currency_code' => 'USD', 'value' => '5.00']];

        if ($captureStatus !== null) {
            $unit['payments']['captures'][0] = ['id' => 'CAP-'.$id, 'status' => $captureStatus, 'amount' => ['currency_code' => 'USD', 'value' => $captured]];
        }

        return ['id' => $id, 'status' => $captureStatus === null ? 'APPROVED' : 'COMPLETED', 'purchase_units' => [$unit]];
    }

    /**
     * 복귀·취소 주소를 만듭니다.
     *
     * @param  string  $path  return 또는 cancel
     * @param  PersonalPayment  $payment  개인결제
     * @param  string  $token  PayPal 주문 ID
     * @return string 주소
     */
    private function callbackUrl(string $path, PersonalPayment $payment, string $token): string
    {
        return '/plugins/g7plus-paypal/payment/'.$path.'?'.http_build_query(['order' => $payment->payment_number, 'token' => $token]);
    }

    /**
     * 서명 검증을 통과하는 캡처 완료 웹훅을 보냅니다.
     *
     * @param  PersonalPayment  $payment  개인결제
     * @param  string  $captureId  캡처 ID
     * @param  array<string, mixed>  $fakes  추가 HTTP 페이크
     * @return TestResponse 응답
     */
    private function sendCaptureCompleted(PersonalPayment $payment, string $captureId, array $fakes = [])
    {
        Http::fake($this->tokenFake() + [
            'api-m.sandbox.paypal.com/v1/notifications/verify-webhook-signature' => Http::response(['verification_status' => 'SUCCESS']),
        ] + $fakes);

        return $this->call('POST', '/plugins/g7plus-paypal/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_PAYPAL_AUTH_ALGO' => 'SHA256withRSA',
            'HTTP_PAYPAL_CERT_URL' => 'https://api.sandbox.paypal.com/v1/notifications/certs/CERT-1',
            'HTTP_PAYPAL_TRANSMISSION_ID' => 'tx-1',
            'HTTP_PAYPAL_TRANSMISSION_SIG' => 'sig',
            'HTTP_PAYPAL_TRANSMISSION_TIME' => '2026-12-27T00:00:00Z',
        ], (string) json_encode([
            'id' => 'WH-1',
            'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
            'resource' => ['id' => $captureId, 'custom_id' => $payment->payment_number],
        ]));
    }

    public function test_link_holder_starts_checkout_for_the_server_charge(): void
    {
        // 마일리지 $1 을 쓴 시도 — PayPal 로는 남은 $4 만 청구한다.
        [$payment, $attempt] = $this->makePersonalPayment([], ['pg_amount' => 4, 'mileage_amount' => 1]);
        Http::fake($this->tokenFake() + [
            self::API.'checkout/orders' => Http::response([
                'id' => 'PP-1',
                'links' => [['href' => 'https://www.sandbox.paypal.com/checkoutnow?token=PP-1', 'rel' => 'payer-action']],
            ]),
        ]);

        $this->postJson(self::CHECKOUT, ['orderId' => $payment->payment_number, 'linkToken' => $payment->link_token_encrypted])
            ->assertOk()
            ->assertJsonPath('data.approve_url', 'https://www.sandbox.paypal.com/checkoutnow?token=PP-1');

        Http::assertSent(function (HttpRequest $r) use ($payment, $attempt): bool {
            if (! str_ends_with($r->url(), '/v2/checkout/orders')) {
                return false;
            }
            $unit = $r->data()['purchase_units'][0];

            return $unit['custom_id'] === $payment->payment_number
                && $unit['invoice_id'] === $payment->payment_number.'-'.$attempt->id
                && $unit['amount'] === ['currency_code' => 'USD', 'value' => '4.00'];
        });
    }

    public function test_checkout_needs_the_link_token(): void
    {
        [$payment] = $this->makePersonalPayment();
        Http::fake();

        $this->postJson(self::CHECKOUT, ['orderId' => $payment->payment_number])->assertNotFound();
        $this->postJson(self::CHECKOUT, ['orderId' => $payment->payment_number, 'linkToken' => 'wrong-token'])->assertNotFound();
        $this->postJson(self::CHECKOUT, ['orderId' => 'PP00000000000000', 'linkToken' => 'x'])->assertNotFound();

        Http::assertNothingSent();
    }

    public function test_checkout_rejects_expired_unstarted_and_unsupported_currency_payments(): void
    {
        [$expired] = $this->makePersonalPayment(['expires_at' => now()->subMinute()]);
        [$otherPg] = $this->makePersonalPayment([], ['pg_provider' => 'tosspayments']);
        [$krw] = $this->makePersonalPayment(['currency' => 'KRW', 'amount' => 5000], ['amount' => 5000, 'pg_amount' => 5000]);
        Http::fake();

        foreach ([[$expired, 'order_not_payable'], [$otherPg, 'payment_method_mismatch'], [$krw, 'currency_not_allowed']] as [$payment, $code]) {
            $this->postJson(self::CHECKOUT, ['orderId' => $payment->payment_number, 'linkToken' => $payment->link_token_encrypted])
                ->assertStatus(422)
                ->assertJsonPath('errors.code', $code);
        }

        Http::assertNothingSent();
    }

    public function test_return_captures_and_marks_paid_and_a_reload_stays_paid(): void
    {
        [$payment, $attempt] = $this->makePersonalPayment();
        Http::fake($this->tokenFake() + [
            self::API.'checkout/orders/PP-2/capture' => Http::response($this->paypalOrder('PP-2', $payment->payment_number, 'COMPLETED'), 201),
            self::API.'checkout/orders/PP-2' => Http::response($this->paypalOrder('PP-2', $payment->payment_number)),
        ]);

        $this->get($this->callbackUrl('return', $payment, 'PP-2'))->assertRedirectContains('pp_result=success');
        $this->get($this->callbackUrl('return', $payment, 'PP-2'))->assertRedirectContains('pp_result=success');

        $this->assertSame(PersonalPaymentStatusEnum::PAID, $payment->fresh()->status);
        $this->assertSame('CAP-PP-2', $attempt->fresh()->transaction_id);
        Http::assertNotSent(fn (HttpRequest $r): bool => str_contains($r->url(), '/refund'));
    }

    public function test_token_of_another_payment_is_not_captured(): void
    {
        [$payment] = $this->makePersonalPayment();
        Http::fake($this->tokenFake() + [self::API.'checkout/orders/OTHER' => Http::response($this->paypalOrder('OTHER', 'PP-SOMEONE-ELSE'))]);

        $this->get($this->callbackUrl('return', $payment, 'OTHER'))->assertRedirectContains('pp_result=failed');

        Http::assertNotSent(fn (HttpRequest $r): bool => str_contains($r->url(), '/capture'));
        $this->assertSame(PersonalPaymentStatusEnum::PENDING, $payment->fresh()->status);
    }

    public function test_wrong_amount_and_pending_captures_are_refunded(): void
    {
        foreach ([['PP-3', 'COMPLETED', '0.50'], ['PP-4', 'PENDING', '5.00']] as [$id, $status, $value]) {
            [$payment] = $this->makePersonalPayment();
            Http::fake($this->tokenFake() + [
                self::API."checkout/orders/{$id}/capture" => Http::response($this->paypalOrder($id, $payment->payment_number, $status, $value), 201),
                self::API."checkout/orders/{$id}" => Http::response($this->paypalOrder($id, $payment->payment_number)),
                self::API."payments/captures/CAP-{$id}/refund" => Http::response(['id' => 'RF', 'status' => 'COMPLETED'], 201),
            ]);

            $this->get($this->callbackUrl('return', $payment, $id))->assertRedirectContains('pp_result=failed');

            Http::assertSent(fn (HttpRequest $r): bool => str_ends_with($r->url(), "/captures/CAP-{$id}/refund"));
            $this->assertSame(PersonalPaymentStatusEnum::PENDING, $payment->fresh()->status);
        }
    }

    public function test_lost_capture_response_is_recovered_from_the_paypal_order(): void
    {
        [$payment] = $this->makePersonalPayment();
        Http::fake($this->tokenFake() + [
            self::API.'checkout/orders/PP-5/capture' => Http::response([], 503),
            self::API.'checkout/orders/PP-5' => Http::sequence()
                ->push($this->paypalOrder('PP-5', $payment->payment_number))
                ->push($this->paypalOrder('PP-5', $payment->payment_number, 'COMPLETED')),
        ]);

        $this->get($this->callbackUrl('return', $payment, 'PP-5'))->assertRedirectContains('pp_result=success');

        $this->assertSame(PersonalPaymentStatusEnum::PAID, $payment->fresh()->status);
    }

    public function test_cancel_closes_the_attempt_only_for_the_browser_that_started_it(): void
    {
        [$payment, $attempt] = $this->makePersonalPayment();
        $token = (string) $payment->link_token_encrypted;
        Http::fake();

        $location = (string) $this->get($this->callbackUrl('cancel', $payment, 'PP-6'))->assertRedirect()->headers->get('Location');
        $this->assertStringNotContainsString($token, $location);
        $this->assertSame(PersonalPaymentTransactionStatusEnum::IN_PROGRESS, $attempt->fresh()->status);

        $this->withUnencryptedCookie(PersonalPaymentReturnTicket::COOKIE, (string) PersonalPaymentReturnTicket::issue($payment, $token)->getValue())
            ->get($this->callbackUrl('cancel', $payment, 'PP-6'))
            ->assertRedirectContains($token.'?pp_result=cancelled');
        $this->assertSame(PersonalPaymentTransactionStatusEnum::CANCELLED, $attempt->fresh()->status);
        $this->assertSame(PersonalPaymentStatusEnum::PENDING, $payment->fresh()->status);
    }

    public function test_partial_refund_goes_through_paypal_and_retries_a_lost_response_with_the_same_key(): void
    {
        [$payment] = $this->makePaid('CAP-7');
        Http::fake($this->tokenFake() + [
            self::API.'payments/captures/CAP-7/refund' => Http::sequence()->push([], 503)->push(['id' => 'RF-7', 'status' => 'COMPLETED'], 201),
        ]);

        $refund = app(PersonalPaymentRefundService::class)->refund($payment, ['amount' => 2, 'reason' => 'Partial'], null);

        $this->assertSame('RF-7', $refund->fresh()->pg_transaction_id);
        $this->assertSame(PersonalPaymentStatusEnum::PARTIAL_REFUNDED, $payment->fresh()->status);

        $sent = Http::recorded(fn (HttpRequest $r): bool => str_ends_with($r->url(), '/refund'))->map(fn (array $pair): HttpRequest => $pair[0]);
        $this->assertCount(2, $sent);
        $this->assertCount(1, $sent->map(fn (HttpRequest $r): string => $r->header('PayPal-Request-Id')[0])->unique());
        $this->assertSame(['value' => '2.00', 'currency_code' => 'USD'], $sent->first()->data()['amount']);
    }

    public function test_void_refunds_only_an_unrecorded_capture(): void
    {
        [$payment, $attempt] = $this->makePaid('CAP-PP-8');
        Http::fake($this->tokenFake() + [
            self::API.'checkout/orders/PP-8' => Http::response($this->paypalOrder('PP-8', $payment->payment_number, 'COMPLETED')),
            self::API.'checkout/orders/PP-9' => Http::response($this->paypalOrder('PP-9', $payment->payment_number, 'COMPLETED')),
            self::API.'checkout/orders/OTHER' => Http::response($this->paypalOrder('OTHER', 'PP-SOMEONE-ELSE', 'COMPLETED')),
            self::API.'payments/captures/CAP-PP-9/refund' => Http::response(['id' => 'RF-9', 'status' => 'COMPLETED'], 201),
        ]);
        $listener = new PersonalPaymentListener;

        foreach (['PP-8', 'OTHER', 'PP-9'] as $token) {
            $this->assertTrue($listener->voidApproval([], $payment, $attempt, ['token' => $token], ['transaction_id' => null])['success']);
        }

        $refunds = Http::recorded(fn (HttpRequest $r): bool => str_contains($r->url(), '/refund'));
        $this->assertCount(1, $refunds);
        $this->assertStringContainsString('/CAP-PP-9/', $refunds->first()[0]->url());
    }

    public function test_webhook_leaves_a_recorded_capture_alone(): void
    {
        [$payment] = $this->makePaid('CAP-10');

        $this->sendCaptureCompleted($payment, 'CAP-10')->assertOk()->assertJsonPath('status', 'already_recorded');

        Http::assertNotSent(fn (HttpRequest $r): bool => str_contains($r->url(), '/refund'));
    }

    public function test_webhook_refunds_a_capture_that_was_never_recorded(): void
    {
        [$payment] = $this->makePersonalPayment([], ['status' => PersonalPaymentTransactionStatusEnum::FAILED]);

        $this->sendCaptureCompleted($payment, 'CAP-11', [
            self::API.'payments/captures/CAP-11' => Http::response(['id' => 'CAP-11', 'status' => 'COMPLETED', 'custom_id' => $payment->payment_number, 'amount' => ['currency_code' => 'USD', 'value' => '5.00']]),
            self::API.'payments/captures/CAP-11/refund' => Http::response(['id' => 'RF-11', 'status' => 'COMPLETED'], 201),
        ])->assertOk()->assertJsonPath('status', 'refunded');

        $this->assertSame(PersonalPaymentStatusEnum::PENDING, $payment->fresh()->status);
    }

    public function test_webhook_asks_for_redelivery_when_paypal_is_unreachable(): void
    {
        [$payment] = $this->makePersonalPayment([], ['status' => PersonalPaymentTransactionStatusEnum::FAILED]);

        $this->sendCaptureCompleted($payment, 'CAP-12', [self::API.'payments/captures/CAP-12' => Http::response([], 503)])->assertStatus(503);
    }

    public function test_other_provider_transactions_are_left_untouched(): void
    {
        [$payment, $attempt] = $this->makePersonalPayment([], ['pg_provider' => 'tosspayments']);
        Http::fake();
        $initial = ['handled' => false, 'success' => false];
        $listener = new PersonalPaymentListener;

        $this->assertSame($initial, $listener->approve($initial, $payment, $attempt, ['token' => 'X']));
        $this->assertSame($initial, $listener->voidApproval($initial, $payment, $attempt));
        $this->assertSame($initial, $listener->refund($initial, $payment, $attempt, 1.0, null, 'k'));
        $this->assertFalse($listener->supportsPartialCancel(false, $attempt));
        Http::assertNothingSent();
    }

    public function test_partial_refund_is_closed_after_the_paypal_window(): void
    {
        [, $recent] = $this->makePaid('CAP-13');
        [, $old] = $this->makePaid('CAP-14');
        $old->forceFill(['paid_at' => now()->subDays(181)])->save();
        $listener = new PersonalPaymentListener;

        $this->assertTrue($listener->supportsPartialCancel(true, $recent));
        $this->assertFalse($listener->supportsPartialCancel(true, $old->fresh()));
    }
}
