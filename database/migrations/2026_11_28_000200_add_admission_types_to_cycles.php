<?php

use App\Support\Database\SqlFile;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        SqlFile::apply('admission/cycle_admission_types.sql');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE admission_cycle_admission_types');
    }
};
