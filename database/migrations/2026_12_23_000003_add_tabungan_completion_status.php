<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tabungans', function (Blueprint $table) {
            $table->string('status', 20)->default('active')->after('target_amount');
            $table->timestamp('completed_at')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        throw new LogicException('This migration is irreversible to preserve completed savings history.');
    }
};
