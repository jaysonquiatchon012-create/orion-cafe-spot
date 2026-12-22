<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('customer_email_notifications', function (Blueprint $table): void {
            // Existing rows have no delivery evidence, so leave their outcome unknown.
            $table->string('delivery_status', 20)->default('unknown');
            $table->unsignedInteger('attempt_count')->default(0);
            $table->timestamp('last_attempted_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->string('last_failure_category', 64)->nullable();
            $table->index(['delivery_status', 'created_at'], 'customer_email_notifications_delivery_status_created_at_idx');
        });
    }

    public function down(): void
    {
        Schema::table('customer_email_notifications', function (Blueprint $table): void {
            $table->dropIndex('customer_email_notifications_delivery_status_created_at_idx');
            $table->dropColumn([
                'delivery_status',
                'attempt_count',
                'last_attempted_at',
                'accepted_at',
                'last_failure_category',
            ]);
        });
    }
};
