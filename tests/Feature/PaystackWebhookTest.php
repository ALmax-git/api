<?php

namespace Tests\Feature;

use Tests\TestCase;

class PaystackWebhookTest extends TestCase
{
    public function test_legacy_wallet_webhook_returns_401_for_an_invalid_signature(): void
    {
        config()->set('services.paystack.secret_key', 'test-paystack-secret');

        $response = $this->postJson('/api/v1/payments/paystack/webhook', [
            'event' => 'charge.success',
            'data' => ['reference' => 'wallet-funding-reference'],
        ], [
            'x-paystack-signature' => 'invalid-signature',
        ]);

        $response->assertUnauthorized();
    }

    public function test_core_x_wallet_webhook_returns_401_for_an_invalid_signature(): void
    {
        config()->set('services.paystack.secret_key', 'test-paystack-secret');

        $response = $this->postJson('/api/v1/os/wallet/funding/paystack/webhook', [
            'event' => 'charge.success',
            'data' => ['reference' => 'wallet-funding-reference'],
        ], [
            'x-paystack-signature' => 'invalid-signature',
        ]);

        $response->assertUnauthorized();
    }

    public function test_unrelated_paystack_events_are_acknowledged_without_wallet_settlement(): void
    {
        $secret = 'test-paystack-secret';
        $payload = [
            'event' => 'customeridentification.success',
            'data' => ['reference' => 'non-wallet-reference'],
        ];
        $content = json_encode($payload, JSON_THROW_ON_ERROR);
        config()->set('services.paystack.secret_key', $secret);

        $response = $this->call(
            'POST',
            '/api/v1/payments/paystack/webhook',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $content, $secret),
            ],
            content: $content,
        );

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Event ignored.');
    }
}
