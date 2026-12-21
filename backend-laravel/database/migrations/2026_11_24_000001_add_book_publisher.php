<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('books', fn (Blueprint $table) => $table->uuid('user_publisher_id')->nullable()->index());
    }

    public function down(): void
    {
        Schema::table('books', function (Blueprint $table) {
            $table->dropIndex(['user_publisher_id']);
            $table->dropColumn('user_publisher_id');
        });
    }
};
