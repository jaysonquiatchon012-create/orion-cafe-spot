<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasColumn('customers', 'email')) {
            throw new \RuntimeException('The customers.email column is missing; customer email uniqueness cannot be enforced.');
        }

        $duplicates = DB::select("select lower(trim(email)) as normalized_email, count(*) as duplicate_count from customers where email is not null and trim(email) <> '' group by lower(trim(email)) having count(*) > 1");
        if ($duplicates !== []) {
            throw new \RuntimeException('Duplicate customer email addresses already exist. Resolve the duplicate email groups before applying the customer email unique index. No customer records were changed.');
        }

        // Historical name and birthday fingerprints must no longer prevent valid shared details.
        Schema::table('customers', function ($table): void {
            $table->dropUnique('customers_identity_hash_unique');
        });

        DB::statement("create unique index customers_email_unique on customers (lower(trim(email))) where email is not null and trim(email) <> ''");
    }

    public function down(): void
    {
        DB::statement('drop index if exists customers_email_unique');
        Schema::table('customers', function ($table): void {
            $table->unique('identity_hash');
        });
    }
};
