<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->unsignedBigInteger('allocation_amount')->nullable()->after('allocation_percentage');
        });
    }

    public function down(): void
    {
        throw new LogicException('This migration is irreversible to preserve savings allocation data.');
    }
};
