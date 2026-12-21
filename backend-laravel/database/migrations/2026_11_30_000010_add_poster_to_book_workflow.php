<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->updatePosterStage(true);
    }

    public function down(): void
    {
        $this->updatePosterStage(false);
    }

    private function updatePosterStage(bool $include): void
    {
        $edition = DB::table('versions')->where('number', 2);
        $raw = $edition->value('completed_stages');
        if ($raw === null) {
            return;
        }

        $stages = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        $updated = [];
        foreach ($stages as $stage) {
            if ($stage['code'] === 'BUILD_POSTER') {
                continue;
            }
            $updated[] = $stage;
            if ($include && $stage['code'] === 'BUILD_COVER') {
                $updated[] = ['code' => 'BUILD_POSTER', 'name' => 'ساخت پوستر'];
            }
        }
        $edition->update(['completed_stages' => json_encode($updated, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
    }
};