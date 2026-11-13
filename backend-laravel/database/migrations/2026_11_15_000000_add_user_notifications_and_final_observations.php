<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('students', 'final_observation')) {
            Schema::table('students', function (Blueprint $table): void {
                $table->text('final_observation')->nullable();
            });
        }

        if (! Schema::hasColumn('notifications', 'user_id')) {
            Schema::table('notifications', function (Blueprint $table): void {
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                $table->index(['user_id', 'is_read'], 'notifications_user_read_index');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('notifications', 'user_id')) {
            Schema::table('notifications', function (Blueprint $table): void {
                $table->dropIndex('notifications_user_read_index');
                $table->dropConstrainedForeignId('user_id');
            });
        }

        if (Schema::hasColumn('students', 'final_observation')) {
            Schema::table('students', function (Blueprint $table): void {
                $table->dropColumn('final_observation');
            });
        }
    }
};
