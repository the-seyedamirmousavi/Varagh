<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('public_highlight_likes', fn (Blueprint $table) => $table->dateTime('created_at', 6)->nullable());
        Schema::table('coreading_members', fn (Blueprint $table) => $table->dateTime('invited_at', 6)->nullable());
    }

    public function down(): void
    {
        Schema::table('public_highlight_likes', fn (Blueprint $table) => $table->dropColumn('created_at'));
        Schema::table('coreading_members', fn (Blueprint $table) => $table->dropColumn('invited_at'));
    }
};
