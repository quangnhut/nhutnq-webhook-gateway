<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Events whose body is kept in MongoDB have no body here.
     */
    public function up(): void
    {
        DB::statement('alter table events alter column body drop not null');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('alter table events alter column body set not null');
    }
};
