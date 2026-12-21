<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('site_metrics', function (Blueprint $table) {
            $table->date('day');
            $table->string('event',32);
            $table->string('source',20);
            $table->unsignedBigInteger('hits')->default(0);
            $table->primary(['day','event','source']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_metrics');
    }
};
