<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE trucks DROP CONSTRAINT IF EXISTS trucks_status_check');
        }
    }

    public function down(): void
    {
        //
    }
};
