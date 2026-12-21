<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «صداها»: audiobooks readers record in the app. A work has chapters (recorded on the phone, uploaded one by one), a
 * category, a cover and an access: FREE for everyone or GOLD for gold members only. It is published at once; readers
 * can rate, comment and report, and enough open reports hide it until an admin decides. Listening is counted per
 * reader, for the creator's numbers and the explore ranking (the minutes that earn money are in listening_minutes).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voice_categories', function (Blueprint $t) {
            $t->string('slug', 40)->primary();
            $t->string('name_fa', 60);
            $t->string('name_en', 60);
            $t->string('emoji', 8);
            $t->integer('sort')->default(0);
        });

        Schema::create('voice_works', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('creator_id')->index();
            $t->string('title', 120);
            $t->text('description')->nullable();
            $t->string('category', 40);
            $t->string('language', 8)->default('fa');
            $t->string('cover_key', 120)->nullable();
            $t->integer('cover_version')->default(0);
            $t->string('access', 6)->default('FREE'); // FREE, GOLD (gold members only)
            $t->string('rights', 16); // OWN, PUBLIC_DOMAIN, PERMISSION
            $t->string('rights_note', 300)->nullable();
            $t->string('status', 10)->default('DRAFT'); // DRAFT, PUBLISHED, HIDDEN (reports / creator), REMOVED (admin)
            $t->string('hidden_reason', 200)->nullable();
            $t->integer('chapter_count')->default(0);
            $t->bigInteger('duration_ms')->default(0);
            $t->integer('listeners')->default(0);       // readers who played it at least a little
            $t->integer('completions')->default(0);     // ... and finished it
            $t->bigInteger('listened_ms')->default(0);
            $t->integer('rating_count')->default(0);
            $t->integer('rating_sum')->default(0);
            $t->integer('comment_count')->default(0);
            $t->integer('open_reports')->default(0);
            $t->dateTime('published_at', 6)->nullable()->index();
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->foreign('creator_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('voice_chapters', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('work_id');
            $t->integer('position');
            $t->string('title', 120);
            $t->string('storage_key', 120);
            $t->string('content_type', 60);
            $t->bigInteger('size_bytes');
            $t->bigInteger('duration_ms');
            $t->string('sha256', 64);
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->foreign('work_id')->references('id')->on('voice_works')->cascadeOnDelete();
            $t->index(['work_id', 'position']);
        });

        Schema::create('voice_listens', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('work_id');
            $t->uuid('user_id')->index();
            $t->uuid('chapter_id')->nullable();
            $t->bigInteger('position_ms')->default(0);
            $t->bigInteger('listened_ms')->default(0);
            $t->boolean('completed')->default(false);
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->unique(['work_id', 'user_id'], 'ux_voice_listen');
            $t->foreign('work_id')->references('id')->on('voice_works')->cascadeOnDelete();
        });

        Schema::create('voice_comments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('work_id');
            $t->uuid('user_id');
            $t->uuid('parent_id')->nullable();
            $t->integer('stars')->nullable(); // 1-5 on a reader's own review (top level), null on replies
            $t->text('body');
            $t->boolean('hidden')->default(false);
            $t->integer('open_reports')->default(0);
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->foreign('work_id')->references('id')->on('voice_works')->cascadeOnDelete();
            $t->index(['work_id', 'created_at']);
        });

        Schema::create('content_reports', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('target_type', 12); // WORK, COMMENT
            $t->uuid('target_id');
            $t->uuid('reporter_id');
            $t->string('reason', 16); // COPYRIGHT, INAPPROPRIATE, SPAM, OTHER
            $t->string('details', 500)->nullable();
            $t->string('status', 10)->default('OPEN'); // OPEN, UPHELD, DISMISSED
            $t->uuid('decided_by')->nullable();
            $t->dateTime('decided_at', 6)->nullable();
            $t->dateTime('created_at', 6);
            $t->dateTime('updated_at', 6);
            $t->unique(['target_type', 'target_id', 'reporter_id'], 'ux_report_once');
            $t->index(['status', 'created_at']);
        });

        DB::table('voice_categories')->insert(array_map(fn ($c) => array_combine(['slug', 'name_fa', 'name_en', 'emoji', 'sort'], $c), [
            ['story', 'داستان', 'Fiction', '📖', 1],
            ['poetry', 'شعر', 'Poetry', '🌙', 2],
            ['kids', 'کودک', 'Kids', '🧸', 3],
            ['history', 'تاریخ', 'History', '🏛', 4],
            ['self', 'خودیاری', 'Self-help', '🌱', 5],
            ['science', 'علم', 'Science', '🔭', 6],
            ['philosophy', 'فلسفه', 'Philosophy', '🦉', 7],
            ['booktalk', 'گپ کتاب', 'Book talk', '🎙', 8],
            ['language', 'آموزش زبان', 'Language', '🗣', 9],
            ['other', 'دیگر', 'Other', '✨', 10],
        ]));
    }

    public function down(): void
    {
        foreach (['content_reports', 'voice_comments', 'voice_listens', 'voice_chapters', 'voice_works', 'voice_categories'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
