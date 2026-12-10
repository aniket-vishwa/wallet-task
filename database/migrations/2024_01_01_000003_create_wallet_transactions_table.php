<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('wallet_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained(); // who initiated
            $table->string('idempotency_key', 100);
            $table->char('request_hash', 64);            // detects same key + different body
            $table->string('type', 16);                  // deposit | transfer
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('fee')->default(0);
            // NOTE: no FK on these two on purpose. An FK takes a shared lock on the wallet row,
            // and later we need an exclusive lock on it -> classic lock-upgrade deadlock.
            $table->unsignedBigInteger('from_wallet_id')->nullable()->index();
            $table->unsignedBigInteger('to_wallet_id')->nullable()->index();
            $table->timestamps();

            // This unique index IS the idempotency guarantee.
            $table->unique(['user_id', 'idempotency_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wallet_transactions');
    }
};
