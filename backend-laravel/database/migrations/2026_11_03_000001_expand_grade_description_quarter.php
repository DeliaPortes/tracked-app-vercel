<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('grade_descriptions', function (Blueprint $table): void {
            $table->string('quarter', 5)->change();
        });
    }

    public function down(): void
    {
        DB::table('grade_descriptions')->where('quarter', 'Final')->delete();

        Schema::table('grade_descriptions', function (Blueprint $table): void {
            $table->string('quarter', 2)->change();
        });
    }
};
