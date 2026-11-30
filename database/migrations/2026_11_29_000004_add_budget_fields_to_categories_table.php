<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->decimal('allocation_percentage', 7, 4)->default(0)->after('type');
            $table->boolean('is_savings')->default(false)->after('allocation_percentage');
        });
    }

    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->dropColumn(['allocation_percentage', 'is_savings']);
        });
    }
};
