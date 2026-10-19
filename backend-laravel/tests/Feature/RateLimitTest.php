<?php

namespace Tests\Feature;

use Tests\TestCase;

class RateLimitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'varagh.security.rate_limit.enabled' => true,
            'varagh.security.rate_limit.auth_per_minute' => 3,
            'varagh.security.rate_limit.callback_per_minute' => 2,
        ]);
    }

    public function test_credential_endpoints_are_throttled_per_client(): void
    {
        $body = ['email' => 'nobody@example.com', 'password' => 'wrong password'];
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/v1/auth/login', $body)->assertUnauthorized();
        }
        $this->postJson('/v1/auth/login', $body)->assertStatus(429)->assertHeader('Retry-After')->assertJsonPath('code', 'RATE_LIMITED');
        // The same budget covers registration, refresh and the SMS endpoints from this client.
        $this->postJson('/v1/auth/refresh', ['refreshToken' => 'x'])->assertStatus(429);
        $this->postJson('/v1/auth/phone/request', ['phone' => '09123456789'])->assertStatus(429);
    }

    public function test_gateway_callbacks_are_throttled_too(): void
    {
        for ($i = 0; $i < 2; $i++) {
            $this->get('/v1/payments/callback/sandbox?ref=SBX-none')->assertOk();
        }
        $this->get('/v1/payments/callback/sandbox?ref=SBX-none')->assertStatus(429);
    }
}
