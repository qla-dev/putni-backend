<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('premium_upgrade_prepayments', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedTinyInteger('credits');
            $table->timestamps();
            $table->primary(['user_id', 'account_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('premium_upgrade_prepayments');
    }
};
