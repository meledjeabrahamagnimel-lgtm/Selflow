<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plusieurs patients pour un même acte (29/12/2026, laboratoire).
 *
 * Le panier n'a qu'une ligne par article : cinq patients pour le même acte
 * font une ligne de quantité 5, et `vente_details.patient_id` n'en retient
 * qu'un. Cette table porte les patients d'une ligne quand ils sont plusieurs ;
 * un seul patient reste dans `patient_id`. La ligne, elle, ne change pas :
 * ni quantité, ni montant, ni ce qui part à la DGI.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('vente_detail_patients')) {
            Schema::create('vente_detail_patients', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('vente_detail_id');
                $table->unsignedBigInteger('client_id')->index();
                $table->timestamps();
                $table->unique(['vente_detail_id', 'client_id'], 'vdp_ligne_patient_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('vente_detail_patients');
    }
};
