<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recouvrements', function (Blueprint $table) {
            $table->enum('statut', ['paye','partiel','rembourse','refus','absent','promesse'])
                ->default('paye')
                ->change();
        });
    }

    public function down(): void
    {
        Schema::table('recouvrements', function (Blueprint $table) {
            // Retour à l'enum d'origine : 'rembourse' retiré
            // Les lignes avec 'rembourse' doivent être traitées manuellement avant rollback
            $table->enum('statut', ['paye','partiel','refus','absent','promesse'])
                ->default('paye')
                ->change();
        });
    }
};
