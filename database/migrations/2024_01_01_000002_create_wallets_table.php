<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('wallets', function (Blueprint $table) {
            $table->id();
            // null for system wallets (external / fee)
            $table->foreignId('user_id')->nullable()->unique()->constrained()->cascadeOnDelete();
            $table->string('type', 16)->default('user'); // user | external | fee
            $table->string('code', 32)->nullable()->unique(); // 'external', 'fee'
            // paise. Signed because the 'external' wallet goes negative (it is the source of deposits)
            $table->bigInteger('balance')->default(0);
            $table->timestamps();
        });

        // Last line of defence: even if app code has a bug, a user wallet can't go below 0.
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'])) {
            DB::statement("ALTER TABLE wallets ADD CONSTRAINT wallets_user_balance_non_negative CHECK (type <> 'user' OR balance >= 0)");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('wallets');
    }
};
