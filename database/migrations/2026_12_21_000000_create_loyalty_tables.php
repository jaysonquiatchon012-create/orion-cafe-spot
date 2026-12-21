<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::table('users', function (Blueprint $table) { $table->string('role')->default('staff'); $table->string('account_status')->default('active'); });
        Schema::create('customers', function (Blueprint $table) {
            $table->id(); $table->string('customer_code')->unique(); $table->string('full_name'); $table->string('mobile_number')->nullable(); $table->string('email')->nullable();
            $table->uuid('qr_token')->unique(); $table->string('account_status')->default('active'); $table->unsignedInteger('active_stamps')->default(0); $table->unsignedInteger('cycle_number')->default(1); $table->timestamps(); $table->index(['full_name', 'customer_code']);
        });
        Schema::create('stamp_transactions', function (Blueprint $table) {
            $table->id(); $table->foreignId('customer_id')->constrained()->cascadeOnDelete(); $table->foreignId('staff_id')->constrained('users'); $table->string('transaction_type');
            $table->unsignedInteger('previous_balance'); $table->unsignedInteger('new_balance'); $table->text('reason')->nullable(); $table->string('idempotency_key')->unique(); $table->unsignedInteger('cycle_number'); $table->timestamps(); $table->index(['customer_id', 'created_at']);
        });
        Schema::create('reward_redemptions', function (Blueprint $table) {
            $table->id(); $table->foreignId('customer_id')->constrained()->cascadeOnDelete(); $table->foreignId('staff_id')->constrained('users'); $table->unsignedInteger('cycle_number'); $table->string('reward_name'); $table->timestamp('redeemed_at'); $table->timestamps(); $table->unique(['customer_id', 'cycle_number', 'reward_name']);
        });
    }
    public function down(): void { Schema::dropIfExists('reward_redemptions'); Schema::dropIfExists('stamp_transactions'); Schema::dropIfExists('customers'); Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['role', 'account_status'])); }
};
