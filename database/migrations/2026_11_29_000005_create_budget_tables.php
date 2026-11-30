<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('budget_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->constrained()->cascadeOnDelete();
            $table->char('month', 7);
            $table->string('source_type', 20);
            $table->unsignedBigInteger('source_id')->nullable();
            $table->decimal('amount', 15, 2);
            $table->timestamps();
            $table->index(['user_id', 'month', 'category_id']);
        });

        Schema::create('budget_sweeps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('source_category_id')->constrained('categories')->cascadeOnDelete();
            $table->foreignId('target_category_id')->constrained('categories')->cascadeOnDelete();
            $table->char('month', 7);
            $table->decimal('amount', 15, 2);
            $table->timestamps();
            $table->index(['user_id', 'month']);
        });

        Schema::create('opening_balances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('month', 7);
            $table->decimal('amount', 15, 2);
            $table->timestamps();
            $table->unique(['user_id', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('opening_balances');
        Schema::dropIfExists('budget_sweeps');
        Schema::dropIfExists('budget_allocations');
    }
};
