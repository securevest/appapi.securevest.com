<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class DataStationService
{
    private string $baseUrl;
    private string $token;

    public function __construct()
    {
        $this->baseUrl = config('services.datastation.base_url');
        $this->token = config('services.datastation.token');
    }

    private function client()
    {
        return Http::withHeaders([
            'Authorization' => "Token {$this->token}",
            'Content-Type' => 'application/json',
        ])->timeout(30);
    }

    private function ajaxClient()
    {
        return Http::withHeaders([
            'Authorization' => "Token {$this->token}",
            'Content-Type' => 'application/json',
        ])->timeout(30)->baseUrl('https://datastationapi.com/ajax');
    }

    public function buyData(int $networkId, string $mobileNumber, int $planId): array
    {
        $response = $this->client()->post("{$this->baseUrl}/data/", [
            'network' => $networkId,
            'mobile_number' => $mobileNumber,
            'plan' => $planId,
            'Ported_number' => true,
        ]);

        return $this->handlePurchaseResponse($response, 'data');
    }

    public function buyAirtime(int $networkId, string $mobileNumber, float $amount): array
    {
        $response = $this->client()->post("{$this->baseUrl}/topup/", [
            'network' => $networkId,
            'amount' => $amount,
            'mobile_number' => $mobileNumber,
            'Ported_number' => true,
            'airtime_type' => 'VTU',
        ]);

        return $this->handlePurchaseResponse($response, 'airtime');
    }

    public function payElectricity(string $discoName, float $amount, string $meterNumber, int $meterTypeId): array
    {
        $response = $this->client()->post("{$this->baseUrl}/billpayment/", [
            'disco_name' => $discoName,
            'amount' => $amount,
            'meter_number' => $meterNumber,
            'MeterType' => $meterTypeId,
        ]);

        return $this->handlePurchaseResponse($response, 'electricity');
    }

    public function buyCable(int $cableNameId, int $cablePlanId, string $smartCardNumber): array
    {
        $response = $this->client()->post("{$this->baseUrl}/cablesub/", [
            'cablename' => $cableNameId,
            'cableplan' => $cablePlanId,
            'smart_card_number' => $smartCardNumber,
        ]);

        return $this->handlePurchaseResponse($response, 'cable');
    }

    public function validateMeter(string $meterNumber, string $discoName, int $meterTypeId): array
    {
        $response = $this->ajaxClient()->get('/validate_meter_number/', [
            'meternumber' => $meterNumber,
            'disconame' => $discoName,
            'mtype' => $meterTypeId,
        ]);

        $body = $response->json();

        Log::info('DataStation meter validation response', [
            'status' => $response->status(),
            'body' => $body,
        ]);

        if (!$response->successful() || ($body['invalid'] ?? true)) {
            return [
                'success' => false,
                'message' => 'Invalid meter number.',
                'raw' => $body,
            ];
        }

        return [
            'success' => true,
            'customer_name' => $body['name'] ?? null,
            'customer_address' => $body['address'] ?? null,
            'raw' => $body,
        ];
    }

    public function validateIuc(string $smartCardNumber, string $cableName): array
    {
        $response = $this->ajaxClient()->get('/validate_iuc/', [
            'smart_card_number' => $smartCardNumber,
            'cablename' => $cableName,
        ]);

        $body = $response->json();

        Log::info('DataStation IUC validation response', [
            'status' => $response->status(),
            'body' => $body,
        ]);

        if (!$response->successful() || ($body['invalid'] ?? true)) {
            return [
                'success' => false,
                'message' => 'Invalid smart card / IUC number.',
                'raw' => $body,
            ];
        }

        return [
            'success' => true,
            'customer_name' => $body['name'] ?? null,
            'raw' => $body,
        ];
    }

    private function handlePurchaseResponse($response, string $context): array
    {
        $body = $response->json();

        Log::info("DataStation {$context} purchase response", [
            'status' => $response->status(),
            'body' => $body,
        ]);

        $status = $body['Status'] ?? null;

        if (!$response->successful() || $status !== 'successful') {
            return [
                'success' => false,
                'message' => $body['api_response'] ?? $body['message'] ?? 'The transaction could not be completed.',
                'raw' => $body,
            ];
        }

        return [
            'success' => true,
            'reference' => $body['ident'] ?? null,
            'external_id' => $body['id'] ?? null,
            'paid_amount' => isset($body['paid_amount'])
                ? (float) $body['paid_amount']
                : (isset($body['plan_amount']) ? (float) $body['plan_amount'] : null),
            'message' => $body['api_response'] ?? 'Transaction successful.',
            'raw' => $body,
        ];
    }


    
}