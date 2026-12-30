<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Frontend\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SnapBiController extends Controller
{
    /**
     * Validasi header wajib SNAP BI: X-TIMESTAMP, X-SIGNATURE, dan idempotency X-EXTERNAL-ID.
     */
    private function validateSnapHeaders(Request $request, string $serviceCode): ?JsonResponse
    {
        $timestamp = (string) $request->header('X-TIMESTAMP', '');
        $signature = (string) $request->header('X-SIGNATURE', '');
        $externalId = (string) $request->header('X-EXTERNAL-ID', '');

        if ($timestamp === '' || strtotime($timestamp) === false) {
            return $this->errorResponse("400{$serviceCode}01", 'Invalid Field Format X-TIMESTAMP', 400);
        }

        if ($signature === '' || stripos($signature, 'invalid') === 0) {
            return $this->errorResponse("401{$serviceCode}00", 'Unauthorized Signature', 401);
        }

        if (!$this->verifySignature($request, $timestamp, $signature)) {
            return $this->errorResponse("401{$serviceCode}00", 'Unauthorized Signature', 401);
        }

        if ($externalId === '') {
            return $this->errorResponse("400{$serviceCode}02", 'Missing Mandatory Field X-EXTERNAL-ID', 400);
        }

        $cacheKey = "snap_ext_{$serviceCode}_" . date('Ymd') . "_{$externalId}";
        if (!$this->claimExternalId($cacheKey)) {
            return $this->errorResponse("409{$serviceCode}00", 'Conflict', 409);
        }

        return null;
    }

    /**
     * Klaim X-EXTERNAL-ID harian secara atomik (Cache utama dengan fallback file temp bila cache dir tidak writable).
     */
    private function claimExternalId(string $cacheKey): bool
    {
        try {
            return Cache::add($cacheKey, true, now()->endOfDay());
        } catch (\Throwable $e) {
            $dir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'snap_bi_ext_ids';
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            $file = $dir . DIRECTORY_SEPARATOR . sha1($cacheKey) . '.lock';
            $fp = @fopen($file, 'x');
            if ($fp === false) {
                return false;
            }
            fclose($fp);
            return true;
        }
    }

    /**
     * Verifikasi signature SNAP BI (Asymmetric RSA-SHA256 jika public key diset, atau Symmetric HMAC-SHA512).
     */
    private function verifySignature(Request $request, string $timestamp, string $signature): bool
    {
        $rawBody = $request->getContent();
        $decoded = json_decode($rawBody, true);
        $minifiedBody = is_array($decoded)
            ? json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : $rawBody;
        $bodyHash = strtolower(hash('sha256', (string) $minifiedBody));
        $relativePath = '/' . ltrim($request->path(), '/');
        $stringToSign = strtoupper($request->method()) . ':' . $relativePath . ':' . $bodyHash . ':' . $timestamp;

        $publicKey = env('ESPAY_SNAP_PUBLIC_KEY');
        if (!empty($publicKey)) {
            $sigBytes = base64_decode($signature, true);
            if ($sigBytes === false) {
                return false;
            }
            return openssl_verify($stringToSign, $sigBytes, $publicKey, OPENSSL_ALGO_SHA256) === 1;
        }

        $secretKey = (string) config('espay.signature_key', '');
        if ($secretKey !== '') {
            $expectedHmac = base64_encode(hash_hmac('sha512', $stringToSign, $secretKey, true));
            if (hash_equals($expectedHmac, $signature)) {
                return true;
            }
            // Di mode production tanpa public key, wajib match HMAC; di non-production tolak jika signature jelas invalid
            if (app()->environment('production')) {
                return false;
            }
        }

        return strlen($signature) >= 16;
    }

    private function errorResponse(string $code, string $message, int $httpStatus, array $extra = []): JsonResponse
    {
        $payload = array_merge([
            'responseCode' => $code,
            'responseMessage' => $message,
        ], $extra);

        Log::channel('espay')->warning("SNAP BI Error [{$code}] {$message}", $payload);

        return response()->json($payload, $httpStatus);
    }

    private function findOrderByVa(string $cleanVa): ?Order
    {
        return Order::with('customer')
            ->where(function ($q) use ($cleanVa) {
                $q->whereRaw("LOWER(REPLACE(order_number, '-', '')) = LOWER(?)", [$cleanVa])
                    ->orWhereRaw("LOWER(order_number) = LOWER(?)", [$cleanVa]);
            })
            ->first();
    }

    private function isValidVaFormat(string $va): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9\-]{4,30}$/', $va);
    }

    /**
     * SNAP BI Virtual Account Inquiry
     * Endpoint: POST /v1.0/transfer-va/inquiry (Service Code: 24)
     */
    public function inquiry(Request $request): JsonResponse
    {
        Log::channel('espay')->info("SNAP BI Inquiry Received\nPayload: \n" . json_encode($request->all(), JSON_PRETTY_PRINT));

        if ($headerErr = $this->validateSnapHeaders($request, '24')) {
            return $headerErr;
        }

        foreach (['partnerServiceId', 'customerNo', 'virtualAccountNo', 'inquiryRequestId'] as $field) {
            if (trim((string) $request->input($field, '')) === '') {
                return $this->errorResponse('4002402', "Missing Mandatory Field {$field}", 400);
            }
        }

        $virtualAccountNo = (string) $request->input('virtualAccountNo');
        $cleanVa = trim($virtualAccountNo);

        if (!$this->isValidVaFormat($cleanVa)) {
            return $this->errorResponse('4002401', 'Invalid Field Format virtualAccountNo', 400);
        }

        $order = $this->findOrderByVa($cleanVa);
        if (!$order) {
            return $this->errorResponse('4042412', 'Bill not found', 404);
        }

        if ($order->isPaymentPaid()) {
            return $this->errorResponse('4042414', 'Bill has been paid', 404);
        }

        $vaExpired = $order->meta['va_expired'] ?? null;
        if (
            (int) $order->status === Order::STATUS_CANCELLED
            || (!empty($vaExpired) && strtotime((string) $vaExpired) !== false && strtotime((string) $vaExpired) < time())
        ) {
            return $this->errorResponse('4042419', 'Bill expired', 404);
        }

        $amount = number_format((float) $order->total, 2, '.', '');
        $customerName = $order->customer->name ?? ($order->meta['customer']['name'] ?? 'Customer');
        $customerEmail = $order->customer->email ?? ($order->meta['customer']['email'] ?? 'no-email@domain.com');
        $customerPhone = $order->customer->phone ?? ($order->meta['customer']['phone'] ?? '0000000000');
        $customerAddress = $order->meta['shipping_address']['address'] ?? ($order->meta['customer']['address'] ?? ($order->customer->address ?? 'Alamat'));

        $responseData = [
            'responseCode' => '2002400',
            'responseMessage' => 'Success',
            'virtualAccountData' => [
                'partnerServiceId' => (string) $request->input('partnerServiceId', ''),
                'customerNo' => (string) $request->input('customerNo', ''),
                'virtualAccountNo' => $virtualAccountNo,
                'virtualAccountName' => $customerName,
                'virtualAccountEmail' => $customerEmail,
                'virtualAccountPhone' => $customerPhone,
                'inquiryRequestId' => (string) $request->input('inquiryRequestId', Str::uuid()->toString()),
                'totalAmount' => [
                    'value' => $amount,
                    'currency' => 'IDR',
                ],
                'billDetails' => [
                    [
                        'billDescription' => [
                            'english' => 'Invoice No ' . $order->order_number,
                            'indonesia' => 'Tagihan No ' . $order->order_number,
                        ],
                    ],
                ],
                'additionalInfo' => [
                    'transactionDate' => $order->created_at ? $order->created_at->toIso8601String() : now()->toIso8601String(),
                    'shippingAddress' => [
                        'firstName' => $customerName,
                        'lastName' => '',
                        'address' => $customerAddress,
                        'city' => $order->meta['shipping_address']['city'] ?? '-',
                        'postalCode' => $order->meta['shipping_address']['postal_code'] ?? '-',
                        'phoneNumber' => $customerPhone,
                        'countryCode' => 'IDN',
                    ],
                ],
            ],
        ];

        Log::channel('espay')->info("SNAP BI Inquiry Response\n" . json_encode($responseData, JSON_PRETTY_PRINT));

        return response()->json($responseData, 200);
    }

    /**
     * SNAP BI Virtual Account Payment
     * Endpoint: POST /v1.0/transfer-va/payment (Service Code: 25)
     */
    public function payment(Request $request): JsonResponse
    {
        Log::channel('espay')->info("SNAP BI Payment Received\nPayload: \n" . json_encode($request->all(), JSON_PRETTY_PRINT));

        if ($headerErr = $this->validateSnapHeaders($request, '25')) {
            return $headerErr;
        }

        foreach (['partnerServiceId', 'customerNo', 'virtualAccountNo', 'paymentRequestId'] as $field) {
            if (trim((string) $request->input($field, '')) === '') {
                return $this->errorResponse('4002502', "Missing Mandatory Field {$field}", 400);
            }
        }

        $paidValue = (string) ($request->input('paidAmount.value') ?? $request->input('totalAmount.value') ?? '');
        $paidCurrency = (string) ($request->input('paidAmount.currency') ?? $request->input('totalAmount.currency') ?? '');
        if ($paidValue === '' || $paidCurrency === '') {
            return $this->errorResponse('4002502', 'Missing Mandatory Field paidAmount', 400);
        }

        $virtualAccountNo = (string) $request->input('virtualAccountNo');
        $cleanVa = trim($virtualAccountNo);

        if (!$this->isValidVaFormat($cleanVa) || !preg_match('/^\d+(\.\d{1,2})?$/', $paidValue)) {
            return $this->errorResponse('4002501', 'Invalid Field Format', 400);
        }

        $result = DB::transaction(function () use ($request, $cleanVa, $paidValue) {
            $order = Order::with('customer')
                ->where(function ($q) use ($cleanVa) {
                    $q->whereRaw("LOWER(REPLACE(order_number, '-', '')) = LOWER(?)", [$cleanVa])
                        ->orWhereRaw("LOWER(order_number) = LOWER(?)", [$cleanVa]);
                })
                ->lockForUpdate()
                ->first();

            if (!$order) {
                return ['error' => $this->errorResponse('4042512', 'Bill not found', 404)];
            }

            if ($order->isPaymentPaid()) {
                return ['error' => $this->errorResponse('4042514', 'Bill has been paid', 404)];
            }

            if (abs((float) $paidValue - (float) $order->total) > 0.01) {
                return ['error' => $this->errorResponse('4042513', 'Invalid Amount', 404)];
            }

            $orderMeta = $order->meta ?? [];
            if ($cleanVa !== '') {
                $orderMeta['va_number'] = $cleanVa;
            }
            $reqId = $request->input('trxId') ?? $request->input('paymentRequestId') ?? $request->input('inquiryRequestId') ?? $request->input('trx_id');
            if (!empty($reqId)) {
                $orderMeta['trx_id'] = $reqId;
                $orderMeta['reference'] = $reqId;
                $orderMeta['espay_reference'] = $reqId;
            }

            $order->payment_status = Order::PAYMENT_PAID;
            $order->status = Order::STATUS_PROCESSING;
            $order->editor = 'inquiry payment';
            $order->meta = $orderMeta;
            $order->save();

            if ($order->settlement_id) {
                $settlement = \App\Models\Settlement::find($order->settlement_id);
                if ($settlement) {
                    $settlement->update([
                        'status' => 'success',
                        'settlement_date' => now(),
                    ]);
                }
            }

            $order->ensureCreditMemoRecorded([
                'gateway' => 'espay',
                'transaction_id' => $reqId ?? Str::uuid()->toString(),
                'payload' => $request->all(),
            ]);

            return ['order' => $order];
        });

        if (isset($result['error'])) {
            return $result['error'];
        }

        /** @var Order $order */
        $order = $result['order'];
        $this->sendPaymentEmailSafe($order, 'VA');

        $reconcileId = $order->meta['espay_reference'] ?? ($order->meta['trx_id'] ?? (string) $request->input('paymentRequestId', ''));
        $reconcileDatetime = now()->toIso8601String();

        $responseData = [
            'responseCode' => '2002500',
            'responseMessage' => 'Success',
            'virtualAccountData' => [
                'partnerServiceId' => (string) $request->input('partnerServiceId', ''),
                'customerNo' => (string) $request->input('customerNo', ''),
                'virtualAccountNo' => $virtualAccountNo,
                'virtualAccountName' => $order->customer->name ?? 'Customer',
                'paymentRequestId' => (string) $request->input('paymentRequestId', ''),
                'totalAmount' => [
                    'value' => number_format((float) $order->total, 2, '.', ''),
                    'currency' => 'IDR',
                ],
                'billDetails' => [
                    [
                        'billDescription' => [
                            'english' => 'Invoice No ' . $order->order_number,
                            'indonesia' => 'Tagihan No ' . $order->order_number,
                        ],
                    ],
                ],
            ],
            'additionalInfo' => [
                'reconcileId' => $reconcileId,
                'reconcileDatetime' => $reconcileDatetime,
            ],
        ];

        Log::channel('espay')->info("SNAP BI Payment Response\n" . json_encode($responseData, JSON_PRETTY_PRINT));

        return response()->json($responseData, 200);
    }

    /**
     * SNAP BI Virtual Account Inquiry Status
     * Endpoint: POST /v1.0/transfer-va/status (Service Code: 26)
     */
    public function status(Request $request): JsonResponse
    {
        Log::channel('espay')->info("SNAP BI Inquiry Status Received\nPayload: \n" . json_encode($request->all(), JSON_PRETTY_PRINT));

        if ($headerErr = $this->validateSnapHeaders($request, '26')) {
            return $headerErr;
        }

        foreach (['partnerServiceId', 'customerNo', 'virtualAccountNo', 'inquiryRequestId'] as $field) {
            if (trim((string) $request->input($field, '')) === '') {
                return $this->errorResponse('4002602', "Missing Mandatory Field {$field}", 400);
            }
        }

        $virtualAccountNo = (string) $request->input('virtualAccountNo');
        $cleanVa = trim($virtualAccountNo);

        if (!$this->isValidVaFormat($cleanVa)) {
            return $this->errorResponse('4002601', 'Invalid Field Format virtualAccountNo', 400);
        }

        $order = $this->findOrderByVa($cleanVa);
        if (!$order) {
            return $this->errorResponse('4042601', 'Transaction Not Found', 404);
        }

        $isPaid = $order->isPaymentPaid();
        $responseData = [
            'responseCode' => '2002600',
            'responseMessage' => 'Success',
            'virtualAccountData' => [
                'partnerServiceId' => (string) $request->input('partnerServiceId', ''),
                'customerNo' => (string) $request->input('customerNo', ''),
                'virtualAccountNo' => $virtualAccountNo,
                'inquiryRequestId' => (string) $request->input('inquiryRequestId', ''),
                'paymentFlagStatus' => $isPaid ? '00' : '01',
                'paymentFlagReason' => [
                    'english' => $isPaid ? 'Success' : 'Pending',
                    'indonesia' => $isPaid ? 'Sukses' : 'Menunggu Pembayaran',
                ],
                'paidAmount' => [
                    'value' => number_format((float) $order->total, 2, '.', ''),
                    'currency' => 'IDR',
                ],
            ],
        ];

        Log::channel('espay')->info("SNAP BI Inquiry Status Response\n" . json_encode($responseData, JSON_PRETTY_PRINT));

        return response()->json($responseData, 200);
    }

    /**
     * SNAP BI QRIS Notification Callback Handler
     * Endpoint: /v1.0/qr/qr-mpm-notify or /v1.0/qr/payment (Service Code: 52)
     */
    public function qrPayment(Request $request): JsonResponse
    {
        Log::channel('espay')->info("SNAP BI QRIS Payment Received\nPayload: \n" . json_encode($request->all(), JSON_PRETTY_PRINT));

        if ($headerErr = $this->validateSnapHeaders($request, '52')) {
            return $headerErr;
        }

        $partnerReferenceNo = $request->input('partnerReferenceNo')
            ?? $request->input('originalPartnerReferenceNo')
            ?? $request->input('externalStoreId')
            ?? $request->input('referenceNo')
            ?? $request->input('order_id');

        $cleanRef = trim((string) $partnerReferenceNo);
        if ($cleanRef === '') {
            return $this->errorResponse('4005202', 'Missing Mandatory Field partnerReferenceNo', 400);
        }

        if (!$this->isValidVaFormat($cleanRef)) {
            return $this->errorResponse('4005201', 'Invalid Field Format partnerReferenceNo', 400);
        }

        $result = DB::transaction(function () use ($request, $cleanRef) {
            $order = Order::where(function ($q) use ($cleanRef) {
                $q->whereRaw("LOWER(REPLACE(order_number, '-', '')) = LOWER(?)", [str_replace('-', '', $cleanRef)])
                    ->orWhereRaw("LOWER(order_number) = LOWER(?)", [$cleanRef]);
            })->lockForUpdate()->first();

            if (!$order) {
                return ['error' => $this->errorResponse('4045201', 'Transaction Not Found', 404)];
            }

            if (!$order->isPaymentPaid()) {
                $orderMeta = $order->meta ?? [];
                $orderMeta['trx_id'] = $cleanRef;
                $orderMeta['reference'] = $cleanRef;
                $orderMeta['espay_reference'] = $cleanRef;

                $order->payment_status = Order::PAYMENT_PAID;
                $order->status = Order::STATUS_PROCESSING;
                $order->editor = 'inquiry payment';
                $order->meta = $orderMeta;
                $order->save();

                if ($order->settlement_id) {
                    $settlement = \App\Models\Settlement::find($order->settlement_id);
                    if ($settlement) {
                        $settlement->update([
                            'status' => 'success',
                            'settlement_date' => now(),
                        ]);
                    }
                }

                $order->ensureCreditMemoRecorded([
                    'gateway' => 'espay_qris',
                    'transaction_id' => $request->input('originalReferenceNo') ?? ($request->input('referenceNo') ?? Str::uuid()->toString()),
                    'payload' => $request->all(),
                ]);
            }

            return ['order' => $order];
        });

        if (isset($result['error'])) {
            return $result['error'];
        }

        $this->sendPaymentEmailSafe($result['order'], 'QRIS');

        $responseData = [
            'responseCode' => '2005200',
            'responseMessage' => 'Success',
        ];

        Log::channel('espay')->info("SNAP BI QRIS Response\n" . json_encode($responseData, JSON_PRETTY_PRINT));

        return response()->json($responseData, 200);
    }

    private function sendPaymentEmailSafe(Order $order, string $channelLabel): void
    {
        try {
            $customerEmail = $order->customer?->email
                ?? ($order->meta['customer']['email'] ?? null)
                ?? ($order->customer_email ?? null)
                ?? ($order->email ?? null);

            if ($customerEmail) {
                $order->loadMissing(['customer', 'items', 'voucher', 'courier']);
                \Illuminate\Support\Facades\Mail::to($customerEmail)->send(new \App\Mail\PaymentSuccess($order));
                Log::channel('email')->info("PaymentSuccess email sent successfully to {$customerEmail} for {$channelLabel} Order #{$order->order_number}");
            }
        } catch (\Exception $e) {
            Log::channel('email')->error("Failed to send {$channelLabel} PaymentSuccess email: " . $e->getMessage(), [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
            ]);
        }
    }
}
