<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('developer_tokens', function (Blueprint $table) {
            $table->string('studio_ui', 12)->default('full');
        });
        Schema::table('audit_log', function (Blueprint $table) {
            $table->uuid('studio_token_id')->nullable();
            $table->index(['studio_token_id', 'occurred_at'], 'audit_studio_device_time');
        });
    }

    public function down(): void
    {
        Schema::table('developer_tokens', function (Blueprint $table) {
            $table->dropColumn('studio_ui');
        });
        Schema::table('audit_log', function (Blueprint $table) {
            $table->dropIndex('audit_studio_device_time');
            $table->dropColumn('studio_token_id');
        });
    }
};
