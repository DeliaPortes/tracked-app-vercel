<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table): void {
            if (! Schema::hasColumn('messages', 'attachment_name')) {
                $table->string('attachment_name')->nullable();
            }
            if (! Schema::hasColumn('messages', 'attachment_mime')) {
                $table->string('attachment_mime', 150)->nullable();
            }
            if (! Schema::hasColumn('messages', 'attachment_data')) {
                $table->mediumBlob('attachment_data')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table): void {
            $columns = [];
            foreach (['attachment_name', 'attachment_mime', 'attachment_data'] as $column) {
                if (Schema::hasColumn('messages', $column)) {
                    $columns[] = $column;
                }
            }
            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
