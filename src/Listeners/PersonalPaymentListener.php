<?php

declare(strict_types=1);

namespace Plugins\G7plus\Paypal\Listeners;

use App\Contracts\Extension\HookListenerInterface;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Modules\Sirsoft\Ecommerce\Models\PersonalPayment;
use Modules\Sirsoft\Ecommerce\Models\PersonalPaymentTransaction;
use Plugins\G7plus\Paypal\Exceptions\PaypalApiException;
use Plugins\G7plus\Paypal\Services\PaypalApiService;
use Plugins\G7plus\Paypal\Services\PaypalCheckoutService;
use Plugins\G7plus\Paypal\Services\PaypalPersonalPaymentService;
use Plugins\G7plus\Paypal\Support\PaypalCurrency;

/**
 * 개인결제(결제 링크) 리스너 — 승인·보상·환불.
 *
 * 이커머스 `personal_payment.*` 필터에 답한다. 계약은 이커머스 `docs/api/personal-payments.md` 「결제 플러그인 연동 계약」
 * 절이 단일 출처다. PayPal 로 낸 거래(`pg_provider = paypal`)가 아니면 받은 결과를 그대로 돌려준다. 개인결제가 없는
 * 이커머스(1.5.0 미만)는 이 필터를 부르지 않으므로 이 리스너도 실행되지 않는다.
 */
class PersonalPaymentListener implements HookListenerInterface
{
    /** PayPal 이 환불을 받는 기간(일) — 캡처 후 180일 */
    private const REFUND_WINDOW_DAYS = 180;

    /**
     * 구독할 훅 매핑 반환
     *
     * @return array<string, array<string, mixed>> 훅 구독 설정
     */
    public static function getSubscribedHooks(): array
    {
        return [
            'sirsoft-ecommerce.personal_payment.approve' => [
                'method' => 'approve',
                'type' => 'filter',
                'priority' => 10,
            ],
            'sirsoft-ecommerce.personal_payment.void_approval' => [
                'method' => 'voidApproval',
                'type' => 'filter',
                'priority' => 10,
            ],
            'sirsoft-ecommerce.personal_payment.refund' => [
                'method' => 'refund',
                'type' => 'filter',
                'priority' => 10,
            ],
            'sirsoft-ecommerce.personal_payment.supports_partial_cancel' => [
                'method' => 'supportsPartialCancel',
                'type' => 'filter',
                'priority' => 10,
            ],
        ];
    }

    /**
     * 기본 핸들러 (미사용)
     *
     * @param  mixed  ...$args  인수
     * @return void 반환값 없음
     */
    public function handle(...$args): void {}

    /**
     * 개인결제를 PayPal 에서 확정합니다.
     *
     * @param  array<string, mixed>  $result  기본 결과
     * @param  PersonalPayment  $payment  개인결제
     * @param  PersonalPaymentTransaction  $transaction  진행 중 시도
     * @param  array<string, mixed>  $callback  콜백 파라미터 (token = PayPal 주문 ID)
     * @return array<string, mixed> 승인 결과
     */
    public function approve(array $result, PersonalPayment $payment, PersonalPaymentTransaction $transaction, array $callback = []): array
    {
        if ($transaction->pg_provider !== PaypalCheckoutService::PROVIDER_ID) {
            return $result;
        }

        return $this->service()->approve($payment, $transaction, (string) ($callback['token'] ?? ''));
    }

    /**
     * 모듈이 승인 뒤 거절한 결제의 캡처를 되돌립니다.
     *
     * @param  array<string, mixed>  $result  기본 결과
     * @param  PersonalPayment  $payment  개인결제
     * @param  PersonalPaymentTransaction  $transaction  시도
     * @param  array<string, mixed>  $callback  콜백 파라미터
     * @param  array<string, mixed>  $approveResult  승인 필터 결과
     * @return array<string, mixed> 보상 결과
     */
    public function voidApproval(array $result, PersonalPayment $payment, PersonalPaymentTransaction $transaction, array $callback = [], array $approveResult = []): array
    {
        if ($transaction->pg_provider !== PaypalCheckoutService::PROVIDER_ID) {
            return $result;
        }

        $voided = $this->service()->voidApproval(
            $payment,
            (string) ($approveResult['transaction_id'] ?? ''),
            (string) ($callback['token'] ?? ''),
        );

        return ['handled' => true, 'success' => $voided, 'error_code' => $voided ? null : 'PG_API_ERROR', 'error_message' => null];
    }

    /**
     * 개인결제를 PayPal 에서 환불합니다.
     *
     * @param  array<string, mixed>  $result  기본 결과
     * @param  PersonalPayment  $payment  개인결제
     * @param  PersonalPaymentTransaction  $transaction  결제완료 거래
     * @param  float  $amount  환불액 (마일리지 몫을 뺀 PG 몫, 주 단위)
     * @param  string|null  $reason  환불 사유
     * @param  string  $idempotencyKey  멱등키 (환불 번호)
     * @return array<string, mixed> 환불 결과 {handled, success, transaction_id, error_code, error_message}
     */
    public function refund(array $result, PersonalPayment $payment, PersonalPaymentTransaction $transaction, float $amount = 0.0, ?string $reason = null, string $idempotencyKey = ''): array
    {
        if ($transaction->pg_provider !== PaypalCheckoutService::PROVIDER_ID) {
            return $result;
        }

        $captureId = (string) ($transaction->transaction_id ?? '');
        if ($captureId === '') {
            return $this->refundFailure('MISSING_CAPTURE_ID', __('g7plus-paypal::messages.refund.missing_capture_id'));
        }

        $currency = strtoupper((string) $payment->currency);

        try {
            $value = PaypalCurrency::majorToValue($amount, $currency);
        } catch (InvalidArgumentException) {
            return $this->refundFailure('INVALID_REFUND_AMOUNT', __('g7plus-paypal::messages.refund.invalid_amount'));
        }

        if ((float) $value <= 0) {
            return $this->refundFailure('INVALID_REFUND_AMOUNT', __('g7plus-paypal::messages.refund.invalid_amount'));
        }

        $send = static fn (): array => app(PaypalApiService::class)->refundCapture(
            $captureId,
            $value,
            $currency,
            $reason ?: __('g7plus-paypal::messages.refund.default_note'),
            $idempotencyKey !== '' ? 'g7-personalrefund-'.$idempotencyKey : 'g7-personalrefund-'.$transaction->id.'-'.$currency.'-'.$value,
            (string) $payment->payment_number,
        );

        try {
            try {
                $response = $send();
            } catch (PaypalApiException $e) {
                if (! $e->isTransient()) {
                    throw $e;
                }

                // 응답을 못 받았을 뿐 환불됐을 수 있다. 운영자가 다시 누르면 새 환불 번호(새 멱등키)라 두 번 나간다 — 같은 키로 한 번 더 확인한다.
                $response = $send();
            }
        } catch (PaypalApiException $e) {
            Log::error('PayPal: personal payment refund failed', [
                'payment_number' => $payment->payment_number,
                'capture_id' => $captureId,
                'value' => $value,
                'currency' => $currency,
                'code' => $e->publicCode(),
                'debug_id' => $e->getDebugId(),
            ]);

            return $this->refundFailure($e->publicCode(), $e->getMessage());
        }

        $status = (string) ($response['status'] ?? '');
        if (! in_array($status, ['COMPLETED', 'PENDING'], true)) {
            return $this->refundFailure('REFUND_'.($status ?: 'UNKNOWN'), __('g7plus-paypal::messages.refund.not_accepted'));
        }

        Log::info('PayPal: personal payment refund succeeded', [
            'payment_number' => $payment->payment_number,
            'refund_id' => $response['id'] ?? null,
            'value' => $value,
            'currency' => $currency,
        ]);

        return [
            'handled' => true,
            'success' => true,
            'transaction_id' => $response['id'] ?? null,
            'error_code' => null,
            'error_message' => null,
        ];
    }

    /**
     * 부분환불 가능 여부를 판정합니다. PayPal 은 캡처 후 180일까지 여러 번 나눠 환불할 수 있습니다.
     *
     * @param  bool  $supported  현재까지의 판정
     * @param  PersonalPaymentTransaction|null  $transaction  결제완료 거래
     * @return bool 부분환불 지원 여부
     */
    public function supportsPartialCancel(bool $supported, $transaction = null): bool
    {
        if (! $supported || ! $transaction instanceof PersonalPaymentTransaction || $transaction->pg_provider !== PaypalCheckoutService::PROVIDER_ID) {
            return $supported;
        }

        return $transaction->paid_at === null || $transaction->paid_at->greaterThan(now()->subDays(self::REFUND_WINDOW_DAYS));
    }

    /**
     * 환불 실패 결과를 만듭니다.
     *
     * @param  string  $code  오류 코드
     * @param  string  $message  오류 메시지
     * @return array<string, mixed> 환불 결과
     */
    private function refundFailure(string $code, string $message): array
    {
        return ['handled' => true, 'success' => false, 'transaction_id' => null, 'error_code' => $code, 'error_message' => $message];
    }

    /**
     * 개인결제 서비스를 가져옵니다.
     *
     * @return PaypalPersonalPaymentService PayPal 개인결제 흐름
     */
    private function service(): PaypalPersonalPaymentService
    {
        return app(PaypalPersonalPaymentService::class);
    }
}
