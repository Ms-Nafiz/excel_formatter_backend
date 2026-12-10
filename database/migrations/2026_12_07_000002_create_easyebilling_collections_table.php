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
        Schema::create('easyebilling_collections', function (Blueprint $table) {
            $table->id();
            $table->string('easyebilling_id')->unique();
            $table->string('customer_id')->index();
            $table->string('customer_name')->nullable();
            $table->text('address')->nullable();
            $table->string('area_name')->nullable();
            $table->string('collected_date_label')->nullable();
            $table->dateTime('collected_at')->nullable()->index();
            $table->date('collection_date')->nullable()->index();
            $table->decimal('amount', 12, 2)->default(0.00);
            $table->string('collected_by')->index();
            $table->string('method', 50)->default('CASH')->index();
            $table->string('cas')->nullable();
            $table->string('box')->nullable();
            $table->string('inv_no')->nullable();
            $table->string('unique_code')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('easyebilling_collections');
    }
};
