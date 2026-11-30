<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('resource_documents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('title');
            $table->string('file_path')->unique();
            $table->timestamp('published_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('resource_documents');
    }
};
