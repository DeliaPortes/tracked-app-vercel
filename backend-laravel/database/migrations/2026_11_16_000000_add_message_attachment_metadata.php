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
                $table->string('attachment_name', 255)->nullable();
            }
            if (! Schema::hasColumn('messages', 'attachment_mime')) {
                $table->string('attachment_mime', 127)->nullable();
            }
        });
    }

    public function down(): void
    {
        $columns = array_values(array_filter(
            ['attachment_name', 'attachment_mime'],
            static fn (string $column): bool => Schema::hasColumn('messages', $column)
        ));

        if ($columns !== []) {
            Schema::table('messages', function (Blueprint $table) use ($columns): void {
                $table->dropColumn($columns);
            });
        }
    }
};
