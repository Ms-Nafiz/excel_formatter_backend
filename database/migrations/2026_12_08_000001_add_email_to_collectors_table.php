<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('collectors', function (Blueprint $table) {
            if (!Schema::hasColumn('collectors', 'email')) {
                $table->string('email')->nullable()->index()->after('name');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('collectors', function (Blueprint $table) {
            if (Schema::hasColumn('collectors', 'email')) {
                $table->dropColumn('email');
            }
        });
    }
};
