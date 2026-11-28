<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notification_preferences', fn (Blueprint $table) => $table->boolean('push_enabled')->default(false));
        Schema::table('notification_campaigns', fn (Blueprint $table) => $table->boolean('push_requested')->default(false));
        Schema::table('notification_outbox', function (Blueprint $table): void {
            $table->timestamp('push_prepared_at')->nullable();
            $table->string('push_error_code', 40)->nullable();
        });
        Schema::create('push_subscriptions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('endpoint_hash', 64)->unique();
            $table->text('endpoint');
            $table->text('p256dh');
            $table->text('auth');
            $table->string('encoding', 20)->default('aes128gcm');
            $table->string('key_id', 60);
            $table->uuid('binding_id');
            $table->char('session_fingerprint', 64);
            $table->char('security_fingerprint', 64);
            $table->string('status', 20)->default('pending');
            $table->char('challenge_digest', 64)->nullable();
            $table->timestamp('challenge_expires_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'status']);
        });
        Schema::create('push_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->uuid('notification_id')->nullable();
            $table->foreign('notification_id')->references('id')->on('notifications')->cascadeOnDelete();
            $table->uuid('push_subscription_id');
            $table->foreign('push_subscription_id')->references('id')->on('push_subscriptions')->cascadeOnDelete();
            $table->uuid('binding_id');
            $table->string('purpose', 20);
            $table->text('payload')->nullable();
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('available_at');
            $table->timestamp('expires_at');
            $table->timestamp('lease_expires_at')->nullable();
            $table->uuid('lease_token')->nullable();
            $table->unsignedSmallInteger('response_code')->nullable();
            $table->string('error_code', 40)->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamps();
            $table->unique(['notification_id', 'push_subscription_id']);
            $table->index(['status', 'available_at', 'id']);
            $table->index(['status', 'lease_expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_deliveries');
        Schema::dropIfExists('push_subscriptions');
        Schema::table('notification_outbox', fn (Blueprint $table) => $table->dropColumn(['push_prepared_at', 'push_error_code']));
        Schema::table('notification_campaigns', fn (Blueprint $table) => $table->dropColumn('push_requested'));
        Schema::table('notification_preferences', fn (Blueprint $table) => $table->dropColumn('push_enabled'));
    }
};
