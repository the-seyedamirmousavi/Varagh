<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reading_chart_notes', function (Blueprint $table): void {
            $table->date('day')->primary();
            $table->string('body', 240);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reading_chart_notes');
    }
};
