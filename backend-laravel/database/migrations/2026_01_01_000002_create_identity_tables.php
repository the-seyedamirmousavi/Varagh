<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use App\Support\Sql;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Accounts and sessions. Accounts created by phone or OpenID Connect have neither a password nor
 * necessarily an e-mail address, so both are optional; the unique indexes ignore NULLs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('email', 254)->nullable();
            $t->string('username', 20);
            $t->string('password_hash', 100)->nullable();
            $t->string('phone', 20)->nullable();
            $t->string('display_name', 40)->default('');
            $t->string('bio', 160)->default('');
            $t->string('avatar_key', 120)->nullable();
            $t->boolean('is_public')->default(false);
            $t->uuid('currently_reading_book_id')->nullable();
            $t->string('roles', 40)->default('USER'); // comma separated: USER, ADMIN
            $t->boolean('enabled')->default(true);
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->foreign('currently_reading_book_id')->references('id')->on('books')->nullOnDelete();
        });
        if (Sql::mysql()) {
            // the connection's collation (utf8mb4_unicode_ci) already compares case-insensitively; NULLs never collide
            DB::statement('create unique index ux_users_email on users (email)');
            DB::statement('create unique index ux_users_username on users (username)');
            DB::statement('create unique index ux_users_phone on users (phone)');
        } else {
            DB::statement('create unique index ux_users_email on users (lower(email))');
            DB::statement('create unique index ux_users_username on users (lower(username))');
            DB::statement('create unique index ux_users_phone on users (phone) where phone is not null');
        }

        // Opaque refresh tokens, stored only as SHA-256 hashes. Rotated on every use; presenting a token
        // that was already used revokes its whole family (theft detection).
        Schema::create('refresh_tokens', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('family_id');
            $t->string('token_hash', 64)->unique('ux_refresh_tokens_hash');
            $t->dateTime('issued_at', 6);
            $t->dateTime('expires_at', 6);
            $t->dateTime('used_at', 6)->nullable();
            $t->dateTime('revoked_at', 6)->nullable();
            $t->string('user_agent', 200)->nullable();
            $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $t->index('user_id', 'ix_refresh_tokens_user');
            $t->index('family_id', 'ix_refresh_tokens_family');
        });

        // A sign-in at an OpenID Connect provider: (provider id, "sub" claim) identifies one reader.
        Schema::create('auth_identities', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('provider', 40);
            $t->string('subject', 255);
            $t->string('email', 254)->nullable();
            $t->dateTime('created_at', 6);
            $t->unique(['provider', 'subject'], 'ux_auth_identity');
            $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $t->index('user_id', 'ix_auth_identities_user');
        });

        // One SMS code. Only an HMAC of the code is stored; attempts are counted so a code cannot be guessed.
        Schema::create('otp_challenges', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('phone', 20);
            $t->string('code_hash', 64);
            $t->dateTime('created_at', 6);
            $t->dateTime('expires_at', 6);
            $t->integer('attempts')->default(0);
            $t->dateTime('consumed_at', 6)->nullable();
            $t->string('client_ip', 64)->nullable();
            $t->index(['phone', 'created_at'], 'ix_otp_challenges_phone');
        });
    }

    public function down(): void
    {
        foreach (['otp_challenges', 'auth_identities', 'refresh_tokens', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
