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
        Schema::create('easyebilling_collector_receives', function (Blueprint $table) {
            $table->id();
            $table->string('collected_by')->index();
            $table->date('from_date')->index();
            $table->date('to_date')->index();
            $table->decimal('cash_collection', 12, 2)->default(0.00);
            $table->decimal('other_collection', 12, 2)->default(0.00);
            $table->decimal('total_collection', 12, 2)->default(0.00);
            $table->decimal('received_cash', 12, 2)->default(0.00);
            $table->decimal('difference', 12, 2)->default(0.00);
            $table->boolean('other_verified')->default(false);
            $table->text('note')->nullable();
            $table->foreignId('received_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('received_at')->nullable();
            $table->timestamps();

            $table->unique(['collected_by', 'from_date', 'to_date'], 'eb_receive_collector_range_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('easyebilling_collector_receives');
    }
};
