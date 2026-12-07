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
        Schema::table('users', function (Blueprint $table) {
            $table->string('easyebilling_url', 255)->nullable()->after('role');
            $table->string('easyebilling_email', 255)->nullable()->after('easyebilling_url');
            $table->text('easyebilling_password')->nullable()->after('easyebilling_email');
            $table->boolean('easyebilling_is_default')->default(false)->after('easyebilling_password');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'easyebilling_url',
                'easyebilling_email',
                'easyebilling_password',
                'easyebilling_is_default',
            ]);
        });
    }
};
