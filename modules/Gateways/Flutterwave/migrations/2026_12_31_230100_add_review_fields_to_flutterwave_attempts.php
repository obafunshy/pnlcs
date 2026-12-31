<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('flutterwave_attempts', function (Blueprint $table) {
            $table->string('review_reason', 64)->nullable();
            // An observed id can conflict with a canonical bound provider id.
            // Keep the observation without replacing the original binding.
            $table->string('review_transaction_id', 80)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('flutterwave_attempts', function (Blueprint $table) {
            $table->dropColumn(['review_reason', 'review_transaction_id']);
        });
    }
};
