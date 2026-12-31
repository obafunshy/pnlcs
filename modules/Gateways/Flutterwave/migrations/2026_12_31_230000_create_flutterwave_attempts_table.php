<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('flutterwave_attempts', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 80)->unique();
            $table->unsignedBigInteger('invoice_id')->index();
            $table->unsignedBigInteger('client_id')->index();
            $table->unsignedBigInteger('amount_minor');
            $table->string('currency', 3);
            $table->string('status', 24);
            $table->string('provider_transaction_id', 80)->nullable()->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('flutterwave_attempts');
    }
};
