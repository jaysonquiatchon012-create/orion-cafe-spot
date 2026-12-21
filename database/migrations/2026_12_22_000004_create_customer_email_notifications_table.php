<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('customer_email_notifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('event_key', 191)->unique();
            $table->string('notification_type', 40);
            $table->timestamps();
            $table->index(['customer_id', 'notification_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_email_notifications');
    }
};
