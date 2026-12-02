<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // If `method` was created with ->enum(), Postgres has a CHECK constraint
        // that would reject 'stripe'. This is a harmless no-op if there isn't one.
        DB::statement('ALTER TABLE payments DROP CONSTRAINT IF EXISTS payments_method_check');

        Schema::table('payments', function (Blueprint $table) {
            $table->string('stripe_session_id')->nullable()->unique();
            $table->text('stripe_url')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['stripe_session_id', 'stripe_url']);
        });
    }
};