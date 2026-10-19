<?php

namespace Tests\Feature;

use Tests\TestCase;

class AuthTest extends TestCase
{
    public function test_register_login_and_profile(): void
    {
        $s = $this->register();
        $this->getJson('/v1/me', $this->h($s))->assertOk()->assertJsonPath('id', $s->userId)
            ->assertJsonMissingPath('passwordHash')->assertJsonMissingPath('password');
        $this->postJson('/v1/auth/login', ['email' => $s->email, 'password' => 'correct horse battery'])
            ->assertOk()->assertJsonStructure(['accessToken']);
    }

    public function test_wrong_password_and_unknown_email_are_indistinguishable(): void
    {
        $s = $this->register();
        $wrong = $this->postJson('/v1/auth/login', ['email' => $s->email, 'password' => 'not the password'])->assertUnauthorized();
        $unknown = $this->postJson('/v1/auth/login', ['email' => 'nobody@example.com', 'password' => 'not the password'])->assertUnauthorized();
        $this->assertSame($wrong->getContent(), $unknown->getContent());
    }

    public function test_duplicate_email_and_invalid_input_are_rejected(): void
    {
        $s = $this->register();
        $this->postJson('/v1/auth/register', ['username' => 'someoneelse', 'email' => strtoupper($s->email), 'password' => 'correct horse battery'])
            ->assertStatus(409)->assertJsonPath('code', 'EMAIL_TAKEN');
        $this->postJson('/v1/auth/register', ['username' => 'Bad Name!', 'email' => 'x@example.com', 'password' => 'short'])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
    }

    public function test_protected_endpoints_require_a_token(): void
    {
        $this->getJson('/v1/me')->assertUnauthorized()->assertJsonPath('code', 'UNAUTHORIZED');
        $this->getJson('/v1/me', ['Authorization' => 'Bearer garbage'])->assertUnauthorized();
    }

    public function test_refresh_rotates_and_reuse_revokes_the_session(): void
    {
        $s = $this->register();
        $rotated = $this->postJson('/v1/auth/refresh', ['refreshToken' => $s->refreshToken])->assertOk()->json();
        $this->assertNotSame($s->refreshToken, $rotated['refreshToken']);

        // Replaying the old token is treated as theft: it fails and kills the whole family...
        $this->postJson('/v1/auth/refresh', ['refreshToken' => $s->refreshToken])->assertUnauthorized();
        // ...including the legitimate, newer token.
        $this->postJson('/v1/auth/refresh', ['refreshToken' => $rotated['refreshToken']])->assertUnauthorized();
    }

    public function test_logout_revokes_the_refresh_token(): void
    {
        $s = $this->register();
        $this->postJson('/v1/auth/logout', ['refreshToken' => $s->refreshToken])->assertNoContent();
        $this->postJson('/v1/auth/refresh', ['refreshToken' => $s->refreshToken])->assertUnauthorized();
    }

    public function test_admin_endpoints_are_forbidden_to_ordinary_users(): void
    {
        $user = $this->register();
        $this->getJson('/v1/admin/books', $this->h($user))->assertForbidden();
        $this->getJson('/v1/admin/books')->assertUnauthorized();
    }

    public function test_malformed_json_is_a_bad_request(): void
    {
        $this->call('POST', '/v1/auth/login', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], '{not json')
            ->assertStatus(400)->assertJsonPath('code', 'BAD_REQUEST');
    }

    public function test_unknown_routes_answer_with_the_error_contract(): void
    {
        $this->getJson('/v1/nope')->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
    }
}
