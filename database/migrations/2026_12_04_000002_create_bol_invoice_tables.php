<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class () extends Migration {
    /**
     * De factuurmail aan Bol-klanten, het uploaden van facturen op verzoek
     * en de eigen mailteksten.
     */
    public function up(): void
    {
        if (! Schema::hasTable('dashed__bol_invoice_mails')) {
            Schema::create('dashed__bol_invoice_mails', function (Blueprint $table) {
                $table->id();
                // Uniek: de rij is de claim, zo gaat er per bestelling hooguit één mail.
                $table->foreignId('order_id')->unique()->constrained('dashed__orders')->cascadeOnDelete();
                $table->string('site_id');
                $table->string('status', 20)->index();
                $table->string('locale', 10)->nullable();
                $table->string('pdf_path')->nullable();
                $table->unsignedInteger('attempts')->default(0);
                $table->timestamp('next_attempt_at')->nullable();
                $table->timestamp('claimed_at')->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->text('error')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('dashed__bol_invoice_uploads')) {
            Schema::create('dashed__bol_invoice_uploads', function (Blueprint $table) {
                $table->id();
                // Uniek: een upload is niet terug te draaien.
                $table->string('shipment_id')->unique();
                $table->string('site_id');
                $table->foreignId('order_id')->nullable()->constrained('dashed__orders')->nullOnDelete();
                $table->string('bol_order_id')->nullable();
                $table->string('status', 20)->index();
                $table->string('process_status_id')->nullable();
                $table->string('pdf_path')->nullable();
                $table->unsignedInteger('attempts')->default(0);
                $table->timestamp('next_attempt_at')->nullable();
                $table->timestamp('claimed_at')->nullable();
                $table->timestamp('uploaded_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->text('error')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('dashed__bol_mail_texts')) {
            Schema::create('dashed__bol_mail_texts', function (Blueprint $table) {
                $table->id();
                $table->string('site_id');
                $table->string('locale', 10);
                $table->foreignId('product_group_id')->nullable()->constrained('dashed__product_groups')->cascadeOnDelete();
                $table->string('subject')->nullable();
                $table->text('body')->nullable();
                $table->text('review_text')->nullable();
                $table->timestamps();

                $table->index(['site_id', 'locale', 'product_group_id'], 'bol_mail_texts_lookup');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('dashed__bol_mail_texts');
        Schema::dropIfExists('dashed__bol_invoice_uploads');
        Schema::dropIfExists('dashed__bol_invoice_mails');
    }
};
