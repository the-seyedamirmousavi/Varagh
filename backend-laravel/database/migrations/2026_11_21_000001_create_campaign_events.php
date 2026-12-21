<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('campaign_events', function (Blueprint $t) {
            $t->id();
            $t->string('title', 120);
            $t->dateTime('started_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_events');
    }
};
