<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * What keeps creators recording: listeners can like a recording (voice_likes, voice_works.like_count), and every like,
 * review, comment, reply and milestone reaches its creator (creator_notifications) — in the app's activity list, and
 * as a short notification on their phone, gathered so a busy day does not ring every minute (pushed_at).
 * push_messages.voice_id: a notification that opens a recording when tapped.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voice_likes', function (Blueprint $t) {
            $t->uuid('work_id');
            $t->uuid('user_id');
            $t->dateTime('created_at', 6);
            $t->primary(['work_id', 'user_id']);
            $t->index('user_id', 'ix_voice_likes_user');
            $t->index('created_at', 'ix_voice_likes_created');
            $t->foreign('work_id')->references('id')->on('voice_works')->cascadeOnDelete();
        });
        if (! Schema::hasColumn('voice_works', 'like_count')) {
            Schema::table('voice_works', fn (Blueprint $t) => $t->integer('like_count')->default(0));
        }

        Schema::create('creator_notifications', function (Blueprint $t) {
            $t->id();
            $t->uuid('user_id'); // who it is for
            $t->uuid('work_id')->nullable();
            $t->string('kind', 16); // LIKE, REVIEW, COMMENT, REPLY, MILESTONE
            $t->uuid('actor_id')->nullable();
            $t->string('detail', 200)->nullable(); // a few words of the comment, or the milestone ("listeners:100")
            $t->dateTime('created_at', 6);
            $t->dateTime('read_at', 6)->nullable();
            $t->dateTime('pushed_at', 6)->nullable();
            $t->index(['user_id', 'created_at'], 'ix_creator_notifications_user');
            $t->index('pushed_at', 'ix_creator_notifications_pushed');
        });

        if (! Schema::hasColumn('push_messages', 'voice_id')) {
            Schema::table('push_messages', fn (Blueprint $t) => $t->uuid('voice_id')->nullable());
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('creator_notifications');
        Schema::dropIfExists('voice_likes');
        if (Schema::hasColumn('voice_works', 'like_count')) {
            Schema::table('voice_works', fn (Blueprint $t) => $t->dropColumn('like_count'));
        }
        if (Schema::hasColumn('push_messages', 'voice_id')) {
            Schema::table('push_messages', fn (Blueprint $t) => $t->dropColumn('voice_id'));
        }
    }
};
