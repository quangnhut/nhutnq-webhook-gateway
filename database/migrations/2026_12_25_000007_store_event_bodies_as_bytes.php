<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * A text column cannot hold null bytes or invalid UTF-8, so bodies are stored as raw bytes.
     */
    public function up(): void
    {
        DB::statement("alter table events alter column body type bytea using convert_to(body, 'UTF8')");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement("alter table events alter column body type text using convert_from(body, 'UTF8')");
    }
};
