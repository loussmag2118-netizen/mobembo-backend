<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Journal des paiements pawaPay (dépôts mobile money des nouveaux pays).
     */
    public function up(): void
    {
        Schema::create('paiements_pawapay', function (Blueprint $table) {
            $table->id();

            $table->foreignId('agence_id')->nullable()->constrained('agences')->nullOnDelete();
            $table->foreignId('ticket_id')->nullable()->constrained('tickets')->nullOnDelete();

            // depositId pawaPay (UUID v4) = reference_paiement des billets
            $table->string('deposit_id', 64)->unique();
            $table->string('provider', 30);                       // ex. MOOV_BFA
            $table->string('country', 2);                         // ex. BF
            $table->string('provider_transaction_id', 100)->nullable();

            // Montant entier, avec sa devise (aucune conversion XAF ↔ XOF)
            $table->decimal('amount', 12, 2);
            $table->string('currency', 3);

            $table->string('payer_msisdn', 30);

            // ACCEPTED, PROCESSING, IN_RECONCILIATION, COMPLETED, FAILED, REJECTED
            $table->string('status', 30)->default('ACCEPTED');
            $table->string('failure_code', 60)->nullable();

            $table->json('pawapay_response')->nullable();
            $table->enum('environment', ['sandbox', 'production'])->default('sandbox');
            $table->boolean('simulation')->default(false);

            $table->timestamps();

            $table->index('status');
            $table->index('payer_msisdn');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paiements_pawapay');
    }
};
