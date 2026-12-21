<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('stamp_transactions', function (Blueprint $table) {
            $table->unsignedInteger('quantity')->default(1);
        });
        \Illuminate\Support\Facades\DB::table('stamp_transactions')->where('transaction_type', 'cycle_reset')->update(['quantity' => 0]);
    }

    public function down(): void
    {
        Schema::table('stamp_transactions', function (Blueprint $table) {
            $table->dropColumn('quantity');
        });
    }
};
