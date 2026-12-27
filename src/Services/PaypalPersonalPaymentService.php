<?php

declare(strict_types=1);

namespace Plugins\G7plus\Paypal\Services;

use App\Support\SiteUrl;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Modules\Sirsoft\Ecommerce\Contracts\Payment\PersonalPaymentLookup;
use Modules\Sirsoft\Ecommerce\Enums\PersonalPaymentStatusEnum;
use Modules\Sirsoft\Ecommerce\Enums\PersonalPaymentTransactionStatusEnum;
use Modules\Sirsoft\Ecommerce\Models\PersonalPayment;
use Modules\Sirsoft\Ecommerce\Models\PersonalPaymentTransaction;
use Modules\Sirsoft\Ecommerce\Repositories\Contracts\PersonalPaymentRepositoryInterface;
use Modules\Sirsoft\Ecommerce\Services\CurrencyConversionService;
use Plugins\G7plus\Paypal\Concerns\SerializesPaymentCallbacks;
use Plugins\G7plus\Paypal\Exceptions\PaypalApiException;
use Plugins\G7plus\Paypal\Exceptions\PaypalCheckoutException;
use Plugins\G7plus\Paypal\Support\PaypalCurrency;

/**
 * 개인결제(결제 링크, 번호 PP…)의 PayPal 흐름.
 *
 * 개인결제는 이커머스 1.5.0 에서 생겼다 — 주문도 클레임도 아니며 `personal_payment.*` 필터로 결제 플러그인에 위임한다.
 * 계약의 단일 출처는 이커머스 `docs/api/personal-payments.md` 「결제 플러그인 연동 계약」 절이다. 그보다 낮은 이커머스에는
 * 관련 클래스가 없으므로, 이 서비스는 `handles()` 가 참일 때만 컨테이너에서 꺼낸다(생성자 주입 금지).
 *
 * 청구액은 서버(`PersonalPaymentLookup::resolvePersonalPaymentCharge()` — 마일리지를 뺀 이번 시도의 몫)가 정하고, 캡처
 * 직전에 PayPal 주문을 다시 조회해 custom_id(개인결제 번호)·금액·통화를 대조한다.
 */
class PaypalPersonalPaymentService
{
    use SerializesPaymentCallbacks;

    /**
     * @param  PaypalApiService  $api  PayPal API
     * @param  PaypalCheckoutService  $checkoutService  허용 통화 판정·승인 주소
     * @param  PersonalPaymentLookup  $lookup  이커머스 개인결제 공개 계약
     * @param  PersonalPaymentRepositoryInterface  $repository  개인결제 조회
     * @param  CurrencyConversionService  $currencyService  통화 소수 자릿수
     */
    public function __construct(
        private readonly PaypalApiService $api,
        private readonly PaypalCheckoutService $checkoutService,
        private readonly PersonalPaymentLookup $lookup,
        private readonly PersonalPaymentRepositoryInterface $repository,
        private readonly CurrencyConversionService $currencyService,
    ) {}

    /**
     * 이 번호가 개인결제 번호인지 판정합니다. 개인결제가 없는 이커머스(1.5.0 미만)에서는 항상 false 입니다.
     *
     * @param  string  $number  주문·결제번호
     * @return bool 개인결제 번호면 true
     */
    public static function handles(string $number): bool
    {
        return interface_exists(PersonalPaymentLookup::class)
            && class_exists(PersonalPayment::class)
            && PersonalPayment::isPersonalPaymentNumber($number);
    }

    /**
     * PayPal 로 시도한 개인결제를 번호로 찾습니다.
     *
     * @param  string  $number  개인결제 번호
     * @return PersonalPayment|null 없거나 다른 PG 로 시도한 건이면 null
     */
    public function find(string $number): ?PersonalPayment
    {
        return $this->lookup->findPersonalPaymentModel($number, PaypalCheckoutService::PROVIDER_ID);
    }

    /**
     * 구매자가 PayPal 화면에서 취소한 시도를 닫습니다. (보류 마일리지 복원 — 개인결제는 결제 대기로 남는다)
     *
     * @param  string  $number  개인결제 번호
     * @return bool 닫았으면 true (결제를 시작한 브라우저가 아니면 이커머스가 아무것도 바꾸지 않고 false)
     */
    public function closeAttempt(string $number): bool
    {
        return $this->lookup->markPersonalPaymentWindowClosed($number, PaypalCheckoutService::PROVIDER_ID, 'USER_CANCEL');
    }

    /**
     * 이 시도의 PayPal 청구액을 계산합니다.
     *
     * @param  PersonalPayment  $payment  개인결제
     * @param  PersonalPaymentTransaction  $transaction  시도
     * @param  bool  $enforceAllowlist  허용 통화 목록 확인 여부 (결제 시작 때만 true — 승인된 결제는 목록 변경과 무관하다)
     * @return array{currency:string, minor:int, decimals:int, value:string} 청구 통화·금액
     *
     * @throws PaypalCheckoutException 청구할 수 없는 통화·금액
     */
    public function resolveCharge(PersonalPayment $payment, PersonalPaymentTransaction $transaction, bool $enforceAllowlist = true): array
    {
        $charge = $this->lookup->resolvePersonalPaymentCharge($payment, $transaction);
        $currency = strtoupper($charge->currency);

        if ($enforceAllowlist ? ! $this->checkoutService->acceptsCurrency($currency) : ! PaypalCurrency::isSupported($currency)) {
            throw new PaypalCheckoutException('currency_not_allowed');
        }

        $minor = $charge->minorUnitAmount;
        if ($minor <= 0) {
            throw new PaypalCheckoutException('invalid_amount');
        }

        $decimals = $this->currencyService->getDecimalPlaces($currency);

        try {
            $value = PaypalCurrency::minorToValue($minor, $decimals, $currency);
        } catch (InvalidArgumentException) {
            throw new PaypalCheckoutException('invalid_amount');
        }

        return ['currency' => $currency, 'minor' => $minor, 'decimals' => $decimals, 'value' => $value];
    }

    /**
     * 진행 중인 시도의 PayPal 주문을 만들고 승인 주소를 반환합니다.
     *
     * @param  string  $number  개인결제 번호
     * @param  string  $linkToken  결제 링크 토큰 — 개인결제에서는 링크를 가진 사람이 곧 결제할 권한이 있는 사람이다
     * @return array{paypal_order_id:string, approve_url:string} PayPal 주문 ID 와 승인 주소
     *
     * @throws PaypalCheckoutException 결제할 수 없는 건 (번호가 없는 것과 토큰이 틀린 것을 구분하지 않는다)
     * @throws PaypalApiException PayPal API 실패
     */
    public function createCheckout(string $number, string $linkToken): array
    {
        $payment = $this->repository->findByNumber($number);
        $expectedToken = (string) ($payment?->link_token_encrypted ?? '');

        // 개인결제 번호는 날짜 기반이라 짐작할 수 있다 — 번호만으로 남의 결제 내용·금액이 담긴 PayPal 화면을 열지 못하게 한다.
        if ($payment === null || $expectedToken === '' || ! hash_equals($expectedToken, $linkToken)) {
            throw new PaypalCheckoutException('order_not_found', 404);
        }

        if ($payment->status !== PersonalPaymentStatusEnum::PENDING || $payment->isPastDue()) {
            throw new PaypalCheckoutException('order_not_payable');
        }

        $transaction = $this->repository->openTransactions((int) $payment->id)
            ->first(static fn (PersonalPaymentTransaction $t): bool => $t->status === PersonalPaymentTransactionStatusEnum::IN_PROGRESS);

        if (! $transaction instanceof PersonalPaymentTransaction || $transaction->pg_provider !== PaypalCheckoutService::PROVIDER_ID) {
            throw new PaypalCheckoutException('payment_method_mismatch');
        }

        if (! $this->api->isConfigured()) {
            throw new PaypalCheckoutException('not_configured', 503);
        }

        $charge = $this->resolveCharge($payment, $transaction);
        // 시도마다 다른 번호를 쓴다 — 캡처를 환불하고 다시 결제할 때 PayPal 이 같은 invoice_id 를 중복으로 거절하지 않게 한다.
        $attemptId = $number.'-'.$transaction->id;
        $settings = plugin_settings(PaypalCheckoutService::PLUGIN_IDENTIFIER);
        $query = '?order='.rawurlencode($number);
        $title = trim((string) $payment->title);

        $payload = [
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'reference_id' => $number,
                'custom_id' => $number,
                'invoice_id' => $attemptId,
                'description' => mb_substr($title !== '' ? $title : $number, 0, 127),
                'amount' => ['currency_code' => $charge['currency'], 'value' => $charge['value']],
            ]],
            'payment_source' => ['paypal' => ['experience_context' => array_filter([
                'brand_name' => mb_substr(trim((string) ($settings['brand_name'] ?? '')), 0, 127),
                'shipping_preference' => 'NO_SHIPPING',
                'user_action' => 'PAY_NOW',
                'return_url' => SiteUrl::absolute('/plugins/'.PaypalCheckoutService::PLUGIN_IDENTIFIER.'/payment/return').$query,
                'cancel_url' => SiteUrl::absolute('/plugins/'.PaypalCheckoutService::PLUGIN_IDENTIFIER.'/payment/cancel').$query,
            ], static fn ($v) => $v !== '')]],
        ];

        $paypalOrder = $this->api->createOrder($payload, 'g7-personal-'.$attemptId.'-'.$charge['currency'].'-'.$charge['minor']);

        $paypalOrderId = (string) ($paypalOrder['id'] ?? '');
        $approveUrl = $this->checkoutService->approveUrlOf($paypalOrder);

        if ($paypalOrderId === '' || $approveUrl === null) {
            throw new PaypalCheckoutException('create_failed', 502);
        }

        Log::info('PayPal: personal payment order created', [
            'payment_number' => $number,
            'paypal_order_id' => $paypalOrderId,
            'currency' => $charge['currency'],
            'value' => $charge['value'],
        ]);

        return ['paypal_order_id' => $paypalOrderId, 'approve_url' => $approveUrl];
    }

    /**
     * 승인된 PayPal 주문을 대조한 뒤 캡처합니다. (`personal_payment.approve` 필터의 본체)
     *
     * @param  PersonalPayment  $payment  개인결제
     * @param  PersonalPaymentTransaction  $transaction  진행 중 시도
     * @param  string  $paypalOrderId  복귀 token (PayPal 주문 ID)
     * @return array<string, mixed> 필터 반환 스키마
     */
    public function approve(PersonalPayment $payment, PersonalPaymentTransaction $transaction, string $paypalOrderId): array
    {
        if (! $this->isPaypalOrderId($paypalOrderId)) {
            return $this->failure('INVALID_CALLBACK');
        }

        try {
            $charge = $this->resolveCharge($payment, $transaction, enforceAllowlist: false);
        } catch (PaypalCheckoutException $e) {
            return $this->failure(strtoupper($e->errorCode));
        }

        try {
            // token 은 브라우저를 거친다 — PayPal 에 조회해 이 개인결제·이 금액의 주문인지 먼저 확인한다.
            $paypalOrder = $this->api->getOrder($paypalOrderId);
            $mismatch = $this->orderMismatch($paypalOrder, $payment, $charge);

            if ($mismatch !== null) {
                Log::warning('PayPal: personal payment order does not match — capture skipped', [
                    'payment_number' => $payment->payment_number,
                    'paypal_order_id' => $paypalOrderId,
                    'reason' => $mismatch,
                ]);

                return $this->failure($mismatch);
            }

            if (($paypalOrder['status'] ?? '') !== 'COMPLETED') {
                $paypalOrder = $this->capture($paypalOrderId);
            }
        } catch (PaypalApiException $e) {
            return $this->failure($e->publicCode(), $e->getMessage());
        }

        $capture = $this->captureOf($paypalOrder);
        $captureId = (string) ($capture['id'] ?? '');
        $status = (string) ($capture['status'] ?? '');

        if ($captureId === '' || in_array($status, ['DECLINED', 'FAILED'], true)) {
            return $this->failure('CAPTURE_'.($status ?: 'FAILED'), null, $paypalOrder);
        }

        $currency = strtoupper((string) ($capture['amount']['currency_code'] ?? ''));
        $captured = PaypalCurrency::valueToMinor((string) ($capture['amount']['value'] ?? ''), $charge['decimals'], $currency);

        // 개인결제에는 카드 「보류」 상태가 없다 — 보류 캡처는 확정할 길이 없으므로 돌려주고 실패로 끝낸다.
        if ($status !== 'COMPLETED' || $currency !== $charge['currency'] || $captured !== $charge['minor']) {
            Log::error('PayPal: personal payment capture not acceptable — refunding', [
                'payment_number' => $payment->payment_number,
                'capture_id' => $captureId,
                'status' => $status,
                'captured' => $capture['amount'] ?? null,
                'expected' => ['currency' => $charge['currency'], 'value' => $charge['value']],
            ]);
            $this->voidCapture($captureId, $currency, (string) $payment->payment_number);

            return $this->failure($status === 'COMPLETED' ? 'AMOUNT_MISMATCH' : 'CAPTURE_'.($status ?: 'FAILED'), null, $paypalOrder);
        }

        Log::info('PayPal: personal payment captured', [
            'payment_number' => $payment->payment_number,
            'capture_id' => $captureId,
            'value' => $charge['value'],
            'currency' => $charge['currency'],
        ]);

        return [
            'handled' => true,
            'success' => true,
            'status' => 'paid',
            'transaction_id' => $captureId,
            'paid_amount' => $captured,
            'raw_response' => $paypalOrder,
            'error_code' => null,
            'error_message' => null,
        ];
    }

    /**
     * 모듈이 승인을 받아들이지 않은 PayPal 주문의 캡처를 되돌립니다. (`personal_payment.void_approval` 필터의 본체)
     *
     * 이미 결제된 건의 복귀 주소를 새로고침해도 모듈은 이 필터를 부르는데, 그때는 캡처 ID 를 모른다. PayPal 주문을 조회해
     * 결제로 기록된 캡처면 그대로 두고, 기록되지 않은 캡처만 환불한다. 캡처가 없으면 빠져나간 돈도 없다.
     *
     * @param  PersonalPayment  $payment  개인결제
     * @param  string  $captureId  승인 결과의 캡처 ID (모르면 빈 문자열)
     * @param  string  $paypalOrderId  복귀 token
     * @return bool 되돌렸거나 되돌릴 돈이 없으면 true
     */
    public function voidApproval(PersonalPayment $payment, string $captureId, string $paypalOrderId): bool
    {
        $currency = strtoupper((string) $payment->currency);

        if ($captureId === '') {
            if (! $this->isPaypalOrderId($paypalOrderId)) {
                return true;
            }

            try {
                $paypalOrder = $this->api->getOrder($paypalOrderId);
            } catch (PaypalApiException $e) {
                return $e->getHttpStatus() === 404;
            }

            // 남의 PayPal 주문 ID 를 붙인 요청으로 다른 결제가 환불되지 않게 한다.
            if ($this->customIdOf($paypalOrder) !== (string) $payment->payment_number) {
                return true;
            }

            $capture = $this->captureOf($paypalOrder);
            $captureId = (string) ($capture['id'] ?? '');

            if ($captureId === '' || ! in_array($capture['status'] ?? '', ['COMPLETED', 'PENDING'], true)) {
                return true;
            }

            $currency = strtoupper((string) ($capture['amount']['currency_code'] ?? $currency));
        }

        if ($this->isRecorded($payment, $captureId)) {
            return true;
        }

        return $this->voidCapture($captureId, $currency, (string) $payment->payment_number);
    }

    /**
     * 캡처 완료 웹훅을 처리합니다 — 결제로 기록되지 않은 캡처면 환불합니다.
     *
     * 보류로 끝난 캡처가 뒤늦게 완료되거나, 캡처 응답을 받지 못한 채 시도가 실패로 닫힌 경우다. 고객은 이미 다시 결제했을 수
     * 있으므로 결제완료로 바꾸지 않고 돌려준다. 복귀 처리와 같은 락을 잡아, 막 기록되는 중인 정상 결제를 환불하지 않는다.
     *
     * @param  string  $number  개인결제 번호
     * @param  string  $captureId  캡처 ID
     * @return string|null 처리 결과 (다시 받아야 하면 null)
     */
    public function handleCaptureCompleted(string $number, string $captureId): ?string
    {
        $lock = null;

        try {
            $lock = $this->acquireOrderCallbackLock($number);
            $payment = $this->repository->findByNumber($number);

            if ($payment === null || $captureId === '') {
                return 'order_not_found';
            }

            if ($this->isRecorded($payment, $captureId)) {
                return 'already_recorded';
            }

            $capture = $this->api->getCapture($captureId);

            if ((string) ($capture['custom_id'] ?? '') !== $number) {
                return 'capture_mismatch';
            }

            if (($capture['status'] ?? '') !== 'COMPLETED') {
                return 'ignored';
            }

            Log::warning('PayPal: personal payment capture is not recorded — refunding', [
                'payment_number' => $number,
                'capture_id' => $captureId,
            ]);

            return $this->voidCapture($captureId, (string) ($capture['amount']['currency_code'] ?? $payment->currency), $number, 'late') ? 'refunded' : null;
        } catch (LockTimeoutException) {
            return null;
        } catch (PaypalApiException $e) {
            return $e->isTransient() ? null : 'failed:'.$e->publicCode();
        } finally {
            $this->releaseOrderCallbackLock($lock);
        }
    }

    /**
     * PayPal 주문을 캡처합니다. 응답을 받지 못했거나 이미 캡처된 주문이면 조회해 실제 결과를 확인합니다.
     *
     * @param  string  $paypalOrderId  PayPal 주문 ID
     * @return array<string, mixed> PayPal 주문 객체
     *
     * @throws PaypalApiException 캡처되지 않은 실패
     */
    private function capture(string $paypalOrderId): array
    {
        try {
            return $this->api->captureOrder($paypalOrderId, 'g7-personalcap-'.$paypalOrderId);
        } catch (PaypalApiException $e) {
            if (! $e->isTransient() && ! $e->hasIssue('ORDER_ALREADY_CAPTURED')) {
                throw $e;
            }

            $paypalOrder = $this->api->getOrder($paypalOrderId);

            if ($this->captureOf($paypalOrder) === []) {
                throw $e;
            }

            return $paypalOrder;
        }
    }

    /**
     * 캡처를 전액 환불합니다. (보상 — 실패하면 운영자 대사용 critical 로그)
     *
     * @param  string  $captureId  캡처 ID
     * @param  string  $currency  통화
     * @param  string  $number  개인결제 번호
     * @param  string  $stage  멱등키 구분 — 보류 중에 거절된 환불의 응답이 완료 뒤 환불에 재생되지 않게 한다
     * @return bool 환불됐으면 true
     */
    private function voidCapture(string $captureId, string $currency, string $number, string $stage = 'approve'): bool
    {
        try {
            $this->api->refundCapture(
                $captureId,
                null,
                $currency,
                __('g7plus-paypal::messages.refund.verification_failed_note'),
                'g7-personalvoid-'.$stage.'-'.$captureId,
                $number,
            );

            return true;
        } catch (PaypalApiException $e) {
            if ($e->hasIssue('CAPTURE_FULLY_REFUNDED')) {
                return true;
            }

            Log::critical('PayPal: personal payment compensating refund failed — manual refund required', [
                'payment_number' => $number,
                'capture_id' => $captureId,
                'error' => $e->getMessage(),
                'debug_id' => $e->getDebugId(),
            ]);

            return false;
        }
    }

    /**
     * 이 캡처가 개인결제의 결제완료 거래로 기록됐는지 확인합니다.
     *
     * @param  PersonalPayment  $payment  개인결제
     * @param  string  $captureId  캡처 ID
     * @return bool 기록됐으면 true
     */
    private function isRecorded(PersonalPayment $payment, string $captureId): bool
    {
        return (string) $this->repository->paidTransaction((int) $payment->id)?->transaction_id === $captureId;
    }

    /**
     * PayPal 주문이 이 개인결제·청구액의 것인지 확인합니다.
     *
     * @param  array<string, mixed>  $paypalOrder  PayPal 주문 객체
     * @param  PersonalPayment  $payment  개인결제
     * @param  array{currency:string, minor:int, decimals:int, value:string}  $charge  청구액
     * @return string|null 어긋난 사유 코드 (일치하면 null)
     */
    private function orderMismatch(array $paypalOrder, PersonalPayment $payment, array $charge): ?string
    {
        if ($this->customIdOf($paypalOrder) !== (string) $payment->payment_number) {
            return 'ORDER_ID_MISMATCH';
        }

        $amount = $paypalOrder['purchase_units'][0]['amount'] ?? [];
        $currency = strtoupper((string) ($amount['currency_code'] ?? ''));
        $minor = PaypalCurrency::valueToMinor((string) ($amount['value'] ?? ''), $charge['decimals'], $currency);

        return $currency === $charge['currency'] && $minor === $charge['minor'] ? null : 'AMOUNT_MISMATCH';
    }

    /**
     * PayPal 주문의 custom_id(개인결제 번호)를 꺼냅니다.
     *
     * @param  array<string, mixed>  $paypalOrder  PayPal 주문 객체
     * @return string custom_id (없으면 빈 문자열)
     */
    private function customIdOf(array $paypalOrder): string
    {
        return (string) ($paypalOrder['purchase_units'][0]['custom_id'] ?? '');
    }

    /**
     * PayPal 주문의 캡처 객체를 꺼냅니다.
     *
     * @param  array<string, mixed>  $paypalOrder  PayPal 주문 객체
     * @return array<string, mixed> 캡처 객체 (없으면 빈 배열)
     */
    private function captureOf(array $paypalOrder): array
    {
        $capture = $paypalOrder['purchase_units'][0]['payments']['captures'][0] ?? null;

        return is_array($capture) ? $capture : [];
    }

    /**
     * PayPal 주문 ID 형식인지 확인합니다.
     *
     * @param  string  $value  확인할 값
     * @return bool 형식이 맞으면 true
     */
    private function isPaypalOrderId(string $value): bool
    {
        return preg_match('/^[A-Za-z0-9-]{1,64}$/D', $value) === 1;
    }

    /**
     * 실패 반환값을 조립합니다.
     *
     * @param  string  $code  실패 코드
     * @param  string|null  $message  실패 사유
     * @param  array<string, mixed>|null  $raw  PayPal 원본 응답
     * @return array<string, mixed> 필터 반환값
     */
    private function failure(string $code, ?string $message = null, ?array $raw = null): array
    {
        return [
            'handled' => true,
            'success' => false,
            'status' => null,
            'transaction_id' => null,
            'paid_amount' => null,
            'raw_response' => $raw,
            'error_code' => $code,
            'error_message' => $message ?? __('g7plus-paypal::messages.errors.capture_failed'),
        ];
    }
}
