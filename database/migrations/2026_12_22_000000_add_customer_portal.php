<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;

return new class extends Migration {
    public function up(): void {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->date('birthday')->nullable();
            $table->text('qr_secret')->nullable();
            $table->char('qr_token_hash', 64)->nullable()->unique();
            $table->char('card_access_token_hash', 64)->nullable()->unique();
            $table->char('identity_hash', 64)->nullable()->unique();
            $table->index(['first_name', 'last_name', 'birthday']);
        });
        Schema::create('stamp_cycles', function (Blueprint $table) {
            $table->id(); $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('cycle_number'); $table->unsignedTinyInteger('active_stamp_count')->default(0);
            $table->timestamp('started_at'); $table->timestamp('completed_at')->nullable(); $table->string('status')->default('active');
            $table->unique(['customer_id', 'cycle_number']); $table->index(['customer_id', 'status']);
        });
        Schema::create('feedback', function (Blueprint $table) {
            $table->id(); $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('category', 50); $table->unsignedTinyInteger('rating'); $table->text('message'); $table->timestamps();
            $table->index('created_at');
        });
        Schema::create('google_wallet_passes', function (Blueprint $table) {
            $table->id(); $table->foreignId('customer_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('issuer_id'); $table->string('class_id'); $table->string('wallet_object_id')->unique();
            $table->string('status')->default('pending'); $table->timestamp('last_synced_at')->nullable(); $table->timestamps();
        });
        DB::table('customers')->orderBy('id')->get()->each(function ($customer) {
            $name=trim((string)$customer->full_name);$parts=preg_split('/\s+/u',$name,2);
            DB::table('customers')->where('id',$customer->id)->update(['first_name'=>$parts[0]??$name,'last_name'=>$parts[1]??'','qr_secret'=>Crypt::encryptString((string)$customer->qr_token),'qr_token_hash'=>hash('sha256',(string)$customer->qr_token)]);
            DB::table('stamp_cycles')->insert(['customer_id'=>$customer->id,'cycle_number'=>$customer->cycle_number,'active_stamp_count'=>$customer->active_stamps,'started_at'=>$customer->created_at,'status'=>'active']);
        });
    }
    public function down(): void {
        Schema::dropIfExists('google_wallet_passes'); Schema::dropIfExists('feedback'); Schema::dropIfExists('stamp_cycles');
        Schema::table('customers', function (Blueprint $table) {
            $table->dropUnique(['qr_token_hash']); $table->dropUnique(['card_access_token_hash']); $table->dropUnique(['identity_hash']);$table->dropIndex(['first_name', 'last_name', 'birthday']);
            $table->dropColumn(['first_name','last_name','birthday','qr_secret','qr_token_hash','card_access_token_hash','identity_hash']);
        });
    }
};
