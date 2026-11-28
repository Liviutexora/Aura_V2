<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table): void {
            $table->index(['notifiable_type', 'notifiable_id', 'read_at', 'created_at'], 'notifications_unread_index');
        });
        Schema::create('notification_preferences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('mission_updates')->default(true);
            $table->boolean('announcements')->default(true);
            $table->unsignedBigInteger('state_version')->default(0);
            $table->timestamps();
        });
        Schema::create('notification_campaigns', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('creator_user_id')->constrained('users')->restrictOnDelete();
            $table->uuid('request_key');
            $table->char('request_fingerprint', 64);
            $table->unique(['creator_user_id', 'request_key']);
            $table->string('title', 160);
            $table->text('body');
            $table->string('category', 30);
            $table->string('target_type', 30)->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('audience', 30);
            $table->json('selector');
            $table->string('status', 20)->default('draft')->index();
            $table->unsignedBigInteger('upper_user_id')->default(0);
            $table->unsignedBigInteger('preparation_cursor')->default(0);
            $table->unsignedInteger('preview_version')->default(0);
            $table->unsignedInteger('recipient_count')->default(0);
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });
        Schema::create('notification_outbox', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('source_key', 160);
            $table->string('source_type', 40);
            $table->unsignedBigInteger('source_id')->nullable();
            $table->uuid('campaign_id')->nullable();
            $table->foreign('campaign_id')->references('id')->on('notification_campaigns')->restrictOnDelete();
            $table->uuid('notification_id')->unique();
            $table->json('payload');
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('available_at')->nullable();
            $table->timestamp('recorded_at')->nullable();
            $table->string('error_code', 60)->nullable();
            $table->timestamps();
            $table->unique(['source_key', 'user_id']);
            $table->index(['status', 'available_at', 'id']);
            $table->index(['campaign_id', 'status']);
        });
        Schema::create('notification_clock', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->timestamp('started_at')->nullable();
        });
        DB::table('notification_clock')->insert(['id' => 1, 'started_at' => null]);
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_clock');
        Schema::dropIfExists('notification_outbox');
        Schema::dropIfExists('notification_campaigns');
        Schema::dropIfExists('notification_preferences');
        Schema::table('notifications', fn (Blueprint $table) => $table->dropIndex('notifications_unread_index'));
    }
};
