<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class () extends Migration {
    /**
     * De factuurgegevens van Bol (bedrijf, btw-nummer, KvK) zijn maar ongeveer
     * een maand op te vragen, dus ze worden bij de import bewaard.
     */
    public function up(): void
    {
        if (Schema::hasTable('dashed__bol_order_details')) {
            return;
        }

        Schema::create('dashed__bol_order_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained('dashed__orders')->cascadeOnDelete();
            $table->json('billing');
            $table->string('company')->nullable();
            $table->string('vat_number')->nullable();
            $table->string('kvk_number')->nullable();
            $table->string('order_reference')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dashed__bol_order_details');
    }
};
