<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('rewards', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->unique();
            $table->unsignedTinyInteger('stamps_required');
            $table->boolean('resets_cycle')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        DB::table('rewards')->insert([
            ['name' => 'Free Upsize', 'stamps_required' => 5, 'resets_cycle' => false, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['name' => 'Free Coffee', 'stamps_required' => 10, 'resets_cycle' => true, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        Schema::table('stamp_transactions', function (Blueprint $table) {
            $table->foreignId('stamp_cycle_id')->nullable()->index()->constrained('stamp_cycles')->nullOnDelete();
        });

        Schema::table('reward_redemptions', function (Blueprint $table) {
            $table->foreignId('stamp_cycle_id')->nullable()->index()->constrained('stamp_cycles')->nullOnDelete();
            $table->foreignId('reward_id')->nullable()->index()->constrained('rewards')->nullOnDelete();
        });

        foreach (DB::table('stamp_cycles')->get(['id', 'customer_id', 'cycle_number']) as $cycle) {
            DB::table('stamp_transactions')->where('customer_id', $cycle->customer_id)->where('cycle_number', $cycle->cycle_number)->update(['stamp_cycle_id' => $cycle->id]);
            DB::table('reward_redemptions')->where('customer_id', $cycle->customer_id)->where('cycle_number', $cycle->cycle_number)->update(['stamp_cycle_id' => $cycle->id]);
        }

        foreach (DB::table('rewards')->get(['id', 'name']) as $reward) {
            DB::table('reward_redemptions')->where('reward_name', $reward->name)->update(['reward_id' => $reward->id]);
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE customers ADD CONSTRAINT customers_active_stamps_range CHECK (active_stamps BETWEEN 0 AND 10)');
            DB::statement('ALTER TABLE stamp_cycles ADD CONSTRAINT stamp_cycles_active_stamps_range CHECK (active_stamp_count BETWEEN 0 AND 10)');
            DB::statement("ALTER TABLE stamp_transactions ADD CONSTRAINT stamp_transactions_quantity_check CHECK ((transaction_type IN ('stamp_added', 'stamp_voided') AND quantity = 1) OR (transaction_type = 'cycle_reset' AND quantity = 0))");
            DB::statement('ALTER TABLE rewards ADD CONSTRAINT rewards_stamps_required_range CHECK (stamps_required BETWEEN 1 AND 10)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE customers DROP CONSTRAINT IF EXISTS customers_active_stamps_range');
            DB::statement('ALTER TABLE stamp_cycles DROP CONSTRAINT IF EXISTS stamp_cycles_active_stamps_range');
            DB::statement('ALTER TABLE stamp_transactions DROP CONSTRAINT IF EXISTS stamp_transactions_quantity_check');
            DB::statement('ALTER TABLE rewards DROP CONSTRAINT IF EXISTS rewards_stamps_required_range');
        }

        Schema::table('stamp_transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('stamp_cycle_id');
        });

        Schema::table('reward_redemptions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('stamp_cycle_id');
            $table->dropConstrainedForeignId('reward_id');
        });

        Schema::dropIfExists('rewards');
    }
};
