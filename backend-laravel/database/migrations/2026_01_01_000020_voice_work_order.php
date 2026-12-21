<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The order a creator gives their recordings on their page (null: newest first, after the ordered ones). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('voice_works', function (Blueprint $t) {
            $t->integer('page_position')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('voice_works', function (Blueprint $t) {
            $t->dropColumn('page_position');
        });
    }
};
