<?php

namespace Tests\Feature;

use App\Models\Frontend\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class SnapBiWebhookTest extends TestCase
{
    /** @var array<int, string> */
    private array $createdOrderIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    protected function tearDown(): void
    {
        if (!empty($this->createdOrderIds)) {
            Order::whereIn('id', $this->createdOrderIds)->delete();
        }
        parent::tearDown();
    }

    private function createTestOrder(array $overrides = []): Order
    {
        $customerId = DB::table('customer.customers')->value('id');
        $storeId = DB::table('store.store')->value('id');

        $order = Order::create(array_merge([
            'id' => (string) Str::uuid(),
            'order_number' => 'IMG-TEST-' . strtoupper(Str::random(6)),
            'order_date' => now()->toDateString(),
            'customer_id' => $customerId,
            'store_id' => $storeId,
            'address_number' => 10167651,
            'status' => Order::STATUS_PENDING_APPROVAL,
            'payment_status' => Order::PAYMENT_UNPAID,
            'jde_push_status' => 0,
            'jde_rm_status' => 0,
            'subtotal' => 1463000.00,
            'dpp_amount' => 1318018.02,
            'ppn_rate' => 11.00,
            'ppn_amount' => 144981.98,
            'tax' => 144981.98,
            'discount' => 0.00,
            'total' => 1463000.00,
            'voucher_nominal' => 0.00,
            'shipping_cost' => 0.00,
            'shipping_cost_subsidy' => 0.00,
            'transaction_fee' => 0.00,
            'deleted' => false,
        ], $overrides));

        $this->createdOrderIds[] = $order->id;
        return $order;
    }

    private function snapHeaders(string $path, array $body, ?string $extId = null, bool $invalidSig = false): array
    {
        $ts = now()->toIso8601String();
        $minified = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $bodyHash = strtolower(hash('sha256', (string) $minified));
        $stringToSign = 'POST:' . $path . ':' . $bodyHash . ':' . $ts;
        $secret = (string) config('espay.signature_key', '852iva0aif00zf14');
        $sig = base64_encode(hash_hmac('sha512', $stringToSign, $secret, true));
        if ($invalidSig) {
            $sig = 'invalid' . $sig;
        }

        return [
            'X-TIMESTAMP' => $ts,
            'X-SIGNATURE' => $sig,
            'X-PARTNER-ID' => 'ESPAY',
            'CHANNEL-ID' => 'ESPAY',
            'X-EXTERNAL-ID' => $extId ?? ('TST' . Str::random(10)),
        ];
    }

    public function test_inquiry_rejects_invalid_signature_with_401(): void
    {
        $body = [
            'partnerServiceId' => ' Espay',
            'customerNo' => 'SGWROYALCORP',
            'virtualAccountNo' => 'IMG-ANY',
            'inquiryRequestId' => 'REQ-SIG-1',
            'trxDateInit' => now()->toIso8601String(),
        ];
        $headers = $this->snapHeaders('/v1.0/transfer-va/inquiry', $body, null, true);

        $this->postJson('/v1.0/transfer-va/inquiry', $body, $headers)
            ->assertStatus(401)
            ->assertJson(['responseCode' => '4012400'])
            ->assertJsonMissingPath('virtualAccountData');
    }

    public function test_inquiry_rejects_missing_and_invalid_format_with_400(): void
    {
        $missingBody = ['partnerServiceId' => ' Espay', 'customerNo' => 'SGWROYALCORP', 'trxDateInit' => now()->toIso8601String()];
        $this->postJson('/v1.0/transfer-va/inquiry', $missingBody, $this->snapHeaders('/v1.0/transfer-va/inquiry', $missingBody))
            ->assertStatus(400)
            ->assertJson(['responseCode' => '4002402'])
            ->assertJsonMissingPath('virtualAccountData');

        $invalidBody = [
            'partnerServiceId' => ' Espay',
            'customerNo' => 'SGWROYALCORP',
            'virtualAccountNo' => 'IMG@#$%',
            'inquiryRequestId' => 'REQ-FMT-1',
            'trxDateInit' => now()->toIso8601String(),
        ];
        $this->postJson('/v1.0/transfer-va/inquiry', $invalidBody, $this->snapHeaders('/v1.0/transfer-va/inquiry', $invalidBody))
            ->assertStatus(400)
            ->assertJson(['responseCode' => '4002401'])
            ->assertJsonMissingPath('virtualAccountData');
    }

    public function test_inquiry_rejects_duplicate_external_id_with_409(): void
    {
        $extId = 'DUP' . Str::random(10);
        $body = [
            'partnerServiceId' => ' Espay',
            'customerNo' => 'SGWROYALCORP',
            'virtualAccountNo' => 'IMG-NOT-EXIST',
            'inquiryRequestId' => 'REQ-DUP-1',
            'trxDateInit' => now()->toIso8601String(),
        ];

        $this->postJson('/v1.0/transfer-va/inquiry', $body, $this->snapHeaders('/v1.0/transfer-va/inquiry', $body, $extId))
            ->assertStatus(404)
            ->assertJsonMissingPath('virtualAccountData');

        $this->postJson('/v1.0/transfer-va/inquiry', $body, $this->snapHeaders('/v1.0/transfer-va/inquiry', $body, $extId))
            ->assertStatus(409)
            ->assertJson(['responseCode' => '4092400'])
            ->assertJsonMissingPath('virtualAccountData');
    }

    public function test_va_inquiry_payment_and_status_lifecycle(): void
    {
        $order = $this->createTestOrder();

        // 1. Inquiry valid unpaid -> 2002400 + transactionDate
        $inqBody = [
            'partnerServiceId' => ' Espay',
            'customerNo' => 'SGWROYALCORP',
            'virtualAccountNo' => $order->order_number,
            'inquiryRequestId' => 'REQ-' . Str::random(6),
            'trxDateInit' => now()->toIso8601String(),
        ];
        $this->postJson('/v1.0/transfer-va/inquiry', $inqBody, $this->snapHeaders('/v1.0/transfer-va/inquiry', $inqBody))
            ->assertStatus(200)
            ->assertJson(['responseCode' => '2002400'])
            ->assertJsonStructure(['virtualAccountData' => ['additionalInfo' => ['transactionDate']]]);

        // 2. Payment with wrong amount -> 4042513 (no virtualAccountData)
        $wrongPay = [
            'partnerServiceId' => ' Espay',
            'customerNo' => 'SGWROYALCORP',
            'virtualAccountNo' => $order->order_number,
            'trxId' => 'TRX-WRONG-1',
            'paymentRequestId' => 'PAY-WRONG',
            'paidAmount' => ['value' => '1000.00', 'currency' => 'IDR'],
            'totalAmount' => ['value' => '1000.00', 'currency' => 'IDR'],
            'trxDateTime' => now()->toIso8601String(),
            'additionalInfo' => ['transactionStatus' => 'S'],
        ];
        $this->postJson('/v1.0/transfer-va/payment', $wrongPay, $this->snapHeaders('/v1.0/transfer-va/payment', $wrongPay))
            ->assertStatus(404)
            ->assertJson(['responseCode' => '4042513'])
            ->assertJsonMissingPath('virtualAccountData');

        // 3. Payment with exact amount -> 2002500 + totalAmount + billDetails + top-level additionalInfo
        $validPay = [
            'partnerServiceId' => ' Espay',
            'customerNo' => 'SGWROYALCORP',
            'virtualAccountNo' => $order->order_number,
            'trxId' => 'TRX-OK-' . Str::random(4),
            'paymentRequestId' => 'PAY-OK-' . Str::random(4),
            'paidAmount' => ['value' => '1463000.00', 'currency' => 'IDR'],
            'totalAmount' => ['value' => '1463000.00', 'currency' => 'IDR'],
            'trxDateTime' => now()->toIso8601String(),
            'additionalInfo' => ['transactionStatus' => 'S'],
        ];
        $this->postJson('/v1.0/transfer-va/payment', $validPay, $this->snapHeaders('/v1.0/transfer-va/payment', $validPay))
            ->assertStatus(200)
            ->assertJson(['responseCode' => '2002500'])
            ->assertJsonStructure([
                'virtualAccountData' => [
                    'totalAmount' => ['value', 'currency'],
                    'billDetails' => [['billDescription' => ['english', 'indonesia']]],
                ],
                'additionalInfo' => ['reconcileId', 'reconcileDatetime'],
            ])
            ->assertJsonMissingPath('virtualAccountData.additionalInfo')
            ->assertJsonMissingPath('virtualAccountData.paidAmount')
            ->assertJsonMissingPath('virtualAccountData.paymentFlagStatus');

        // 4. Inquiry after paid -> 4042414 (no virtualAccountData)
        $this->postJson('/v1.0/transfer-va/inquiry', $inqBody, $this->snapHeaders('/v1.0/transfer-va/inquiry', $inqBody))
            ->assertStatus(404)
            ->assertJson(['responseCode' => '4042414'])
            ->assertJsonMissingPath('virtualAccountData');

        // 5. Status check -> 2002600 with paymentFlagStatus 00
        $this->postJson('/v1.0/transfer-va/status', $inqBody, $this->snapHeaders('/v1.0/transfer-va/status', $inqBody))
            ->assertStatus(200)
            ->assertJsonPath('responseCode', '2002600')
            ->assertJsonPath('virtualAccountData.paymentFlagStatus', '00');
    }

    public function test_qr_mpm_notify_marks_order_paid(): void
    {
        $order = $this->createTestOrder();

        $body = [
            'partnerReferenceNo' => $order->order_number,
            'originalReferenceNo' => 'QR-' . Str::random(6),
            'latestTransactionStatus' => '00',
        ];
        $this->postJson('/v1.0/qr/qr-mpm-notify', $body, $this->snapHeaders('/v1.0/qr/qr-mpm-notify', $body))
            ->assertStatus(200)
            ->assertJson(['responseCode' => '2005200']);

        $this->assertEquals(Order::PAYMENT_PAID, (int) $order->fresh()->payment_status);
    }
}
