<?php

declare(strict_types=1);

namespace Plugins\G7plus\Paypal\Tests\Feature;

use App\Models\User;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Plugins\G7plus\Paypal\Support\ShopRedirectUrl;
use Plugins\G7plus\Paypal\Tests\Concerns\CreatesPaypalOrders;
use Plugins\G7plus\Paypal\Tests\PluginTestCase;

/**
 * 결제 뒤 돌아가는 주소 — 사람이 여는 화면은 「사용자 화면 URL」, PayPal 이 서버로 돌려보내는 주소는 사이트 주소.
 *
 * 코어 7.2.0 의 「사용자 화면 URL」(외부 화면)을 쓰는 사이트에서 결제 완료·실패 화면이 G7 서버 주소로
 * 떨어지지 않게 잠근다. 반대로 PayPal 복귀·취소 주소를 외부 화면으로 보내면 캡처가 일어나지 않는다.
 */
class UserScreenUrlRedirectTest extends PluginTestCase
{
    use CreatesPaypalOrders;

    private const SITE = 'https://site.example.test';

    private const SCREEN = 'https://front.example.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->usePaypalSettings();

        config(['app.url' => self::SITE, 'g7_settings.core.general.user_screen_url' => self::SCREEN]);
    }

    public function test_success_and_fail_urls_use_the_user_screen_url(): void
    {
        $success = ShopRedirectUrl::success('O-792');
        $fail = ShopRedirectUrl::fail(['error' => 'X']);

        $this->assertStringStartsWith(self::SCREEN.'/', $success);
        $this->assertStringContainsString('O-792', $success);
        $this->assertStringStartsWith(self::SCREEN.'/', $fail);
        $this->assertStringContainsString('error=X', $fail);
    }

    public function test_site_url_is_used_when_the_user_screen_url_is_empty(): void
    {
        config(['g7_settings.core.general.user_screen_url' => '']);

        $this->assertStringStartsWith(self::SITE.'/', ShopRedirectUrl::success('O-793'));
    }

    public function test_cancel_redirects_to_the_user_screen(): void
    {
        $order = $this->createPaypalOrder(12.50, 'USD', ['payment_meta' => $this->createdMeta('PPO-31')]);
        Http::fake();

        $location = $this->get('/plugins/g7plus-paypal/payment/cancel?'.http_build_query(['order' => $order->order_number, 'token' => 'PPO-31']))
            ->assertRedirect()
            ->headers->get('Location');

        $this->assertStringStartsWith(self::SCREEN.'/', (string) $location);
        $this->assertStringContainsString('error=USER_CANCEL', (string) $location);
    }

    public function test_paypal_return_and_cancel_urls_stay_on_the_site_url(): void
    {
        Http::fake($this->tokenFake() + [
            'api-m.sandbox.paypal.com/v2/checkout/orders' => Http::response([
                'id' => 'PPO-32',
                'status' => 'PAYER_ACTION_REQUIRED',
                'links' => [['href' => 'https://www.sandbox.paypal.com/checkoutnow?token=PPO-32', 'rel' => 'payer-action']],
            ], 200),
        ]);
        $order = $this->createPaypalOrder(12.50);

        $this->actingAs(User::find($order->user_id))
            ->postJson('/api/plugins/g7plus-paypal/payment/checkout', ['orderId' => $order->order_number])
            ->assertOk();

        Http::assertSent(function (HttpRequest $request) {
            if (! str_ends_with($request->url(), '/v2/checkout/orders')) {
                return false;
            }

            $context = $request->data()['payment_source']['paypal']['experience_context'];

            return str_starts_with($context['return_url'], self::SITE.'/plugins/g7plus-paypal/payment/return')
                && str_starts_with($context['cancel_url'], self::SITE.'/plugins/g7plus-paypal/payment/cancel');
        });
    }
}
