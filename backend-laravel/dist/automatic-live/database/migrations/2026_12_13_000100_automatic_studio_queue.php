<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('studio_book_work', function (Blueprint $t) {
            $t->uuid('studio_instance')->nullable()->index();
            $t->string('auto_kind', 12)->nullable();
            $t->json('required_stages')->nullable();
            $t->dateTime('retry_after')->nullable();
            $t->unsignedInteger('art_version')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('studio_book_work', function (Blueprint $t) {
            $t->dropIndex(['studio_instance']);
            $t->dropColumn(['studio_instance','auto_kind','required_stages','retry_after','art_version']);
        });
    }
};
