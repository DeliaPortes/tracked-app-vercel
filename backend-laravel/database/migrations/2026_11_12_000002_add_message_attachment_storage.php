<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table): void {
            $table->longText('attachment_data')->nullable();
            $table->string('attachment_mime_type', 100)->nullable();
            $table->string('attachment_name', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table): void {
            $table->dropColumn(['attachment_data', 'attachment_mime_type', 'attachment_name']);
        });
    }
};
