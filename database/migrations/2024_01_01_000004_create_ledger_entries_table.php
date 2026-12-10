<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Append-only. We never update or delete rows here.
        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('wallet_transaction_id')->constrained('wallet_transactions');
            $table->foreignId('wallet_id')->constrained('wallets');
            $table->string('direction', 6);                 // debit | credit
            $table->string('entry_type', 16)->default('principal'); // principal | fee
            $table->unsignedBigInteger('amount');
            $table->bigInteger('balance_after');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['wallet_id', 'id']); // history query
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
    }
};
