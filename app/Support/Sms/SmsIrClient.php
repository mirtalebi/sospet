<?php

namespace App\Support\Sms;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class SmsIrClient
{
    public function sendVerify(string $mobile, string $code): bool
    {
        $apiKey = (string) config('services.sms_ir.api_key');
        $templateId = config('services.sms_ir.template_id');
        $parameterName = (string) config('services.sms_ir.parameter_name', 'Code');
        $endpoint = (string) config('services.sms_ir.endpoint', 'https://api.sms.ir/v1/send/verify');

        if ($apiKey === '' || blank($templateId)) {
            Log::error('SMS.ir credentials are not configured.');

            return false;
        }

        $payload = [
            'mobile' => $this->normalizeMobile($mobile),
            'templateId' => (int) $templateId,
            'parameters' => [
                [
                    'name' => $parameterName,
                    'value' => $code,
                ],
            ],
        ];

        try {
            $response = Http::timeout(10)
                ->acceptJson()
                ->withHeaders([
                    'x-api-key' => $apiKey,
                ])
                ->post($endpoint, $payload);

            if (! $response->successful()) {
                Log::warning('SMS.ir verify request failed.', [
                    'status' => $response->status(),
                ]);

                return false;
            }

            if ((int) $response->json('status') !== 1) {
                Log::warning('SMS.ir verify API returned non-success status.', [
                    'status' => $response->json('status'),
                    'message' => $response->json('message'),
                ]);

                return false;
            }

            return true;
        } catch (Throwable $exception) {
            Log::error('SMS.ir verify request threw an exception.', [
                'exception' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    private function normalizeMobile(string $mobile): string
    {
        $digits = preg_replace('/\D+/', '', $mobile) ?? '';

        return ltrim($digits, '0');
    }
}
