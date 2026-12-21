<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Every reader's page is public: there is no private profile any more (new accounts are public by default). */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->where('is_public', false)->update(['is_public' => true]);
    }

    public function down(): void
    {
        // Who had chosen private is not remembered; nothing to undo.
    }
};
