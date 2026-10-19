<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* Listening progress, reading library, sessions, the social graph and the audit trail. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audio_progress', function (Blueprint $t) {
            $t->uuid('user_id');
            $t->uuid('book_id');
            $t->uuid('track_id')->nullable();
            $t->bigInteger('position_ms');
            $t->boolean('completed')->default(false);
            $t->dateTime('client_updated_at', 6);
            $t->dateTime('updated_at', 6);
            $t->primary(['user_id', 'book_id']);
            $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $t->foreign('book_id')->references('id')->on('books')->cascadeOnDelete();
            $t->foreign('track_id')->references('id')->on('audio_tracks')->nullOnDelete();
            $t->index(['user_id', 'updated_at'], 'ix_audio_progress_user');
        });

        Schema::create('library_entries', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('book_id');
            $t->string('status', 16);
            $t->integer('rating')->nullable();
            $t->float('progress_percent')->nullable();
            $t->integer('current_page')->nullable();
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $t->foreign('book_id')->references('id')->on('books')->cascadeOnDelete();
            $t->unique(['user_id', 'book_id'], 'ux_library_user_book');
            $t->index('book_id', 'ix_library_book');
        });

        Schema::create('reading_sessions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('book_id');
            $t->dateTime('started_at', 6);
            $t->dateTime('ended_at', 6);
            $t->integer('pages_read');
            $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $t->foreign('book_id')->references('id')->on('books')->cascadeOnDelete();
            $t->unique(['user_id', 'book_id', 'started_at'], 'ux_reading_session');
            $t->index(['user_id', 'started_at'], 'ix_reading_sessions_user');
        });

        Schema::create('follows', function (Blueprint $t) {
            $t->uuid('follower_id');
            $t->uuid('followee_id');
            $t->dateTime('created_at', 6);
            $t->primary(['follower_id', 'followee_id']);
            $t->foreign('follower_id')->references('id')->on('users')->cascadeOnDelete();
            $t->foreign('followee_id')->references('id')->on('users')->cascadeOnDelete();
            $t->index('followee_id', 'ix_follows_followee');
        });

        Schema::create('feed_events', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('book_id');
            $t->string('type', 10);
            $t->float('progress_percent')->nullable();
            $t->dateTime('created_at', 6);
            $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $t->foreign('book_id')->references('id')->on('books')->cascadeOnDelete();
            $t->index(['user_id', 'created_at'], 'ix_feed_events_user');
        });

        // Security-relevant events (payments, entitlements, admin changes). Details never hold secrets.
        Schema::create('audit_log', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->dateTime('occurred_at', 6);
            $t->uuid('actor_id')->nullable();
            $t->string('actor_type', 10);
            $t->string('action', 60);
            $t->string('entity_type', 40);
            $t->string('entity_id', 64)->nullable();
            $t->text('details')->nullable();
            $t->index(['entity_type', 'entity_id'], 'ix_audit_entity');
            $t->index('occurred_at', 'ix_audit_time');
        });
    }

    public function down(): void
    {
        foreach (['audit_log', 'feed_events', 'follows', 'reading_sessions', 'library_entries', 'audio_progress'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
