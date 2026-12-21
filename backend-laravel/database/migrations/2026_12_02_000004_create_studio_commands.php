<?php

use App\Http\Controllers\Panel\StudioCommandController;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('studio_commands', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->json('configuration');
            $table->unsignedSmallInteger('weight')->default(25);
            $table->boolean('paused')->default(false);
            $table->unsignedInteger('completed')->default(0);
            $table->timestamps();
        });
        Schema::table('studio_book_work', function (Blueprint $table): void {
            $table->uuid('studio_command_id')->nullable()->index();
        });
        $legacy = DB::table('app_settings')->where('key', StudioCommandController::KEY)->value('value');
        if ($legacy !== null) {
            DB::table('studio_commands')->insert([
                'id' => (string) Str::uuid(), 'configuration' => $legacy,
                'weight' => 25, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('studio_book_work', fn (Blueprint $table) => $table->dropColumn('studio_command_id'));
        Schema::dropIfExists('studio_commands');
    }
};
