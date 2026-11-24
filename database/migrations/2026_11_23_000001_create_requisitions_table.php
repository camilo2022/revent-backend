<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Solicitudes: una sola tabla para todos los tipos. El tipo es un subítem (ítem "Tipos de solicitud") y su estructura
     * de campos vive en el settings del subítem; aquí se guardan las respuestas (data) y una copia de esos campos (fields).
     */
    public function up(): void
    {
        Schema::create('requisitions', function (Blueprint $table) {
            $table->id()->comment('Identificador');
            $table->foreignId('request_type_id')->constrained('subitems')->cascadeOnUpdate()->restrictOnDelete()->comment('Tipo de solicitud (subítem)');
            $table->foreignIdFor(User::class)->constrained()->cascadeOnUpdate()->restrictOnDelete()->comment('Usuario que crea la solicitud');
            $table->date('date')->comment('Fecha de la solicitud');
            $table->string('status', 20)->default('pending')->comment('Estado');
            $table->text('observation')->nullable()->comment('Observación de quien crea la solicitud');
            $table->text('status_observation')->nullable()->comment('Observación de quien gestiona (último cambio de estado)');
            $table->json('data')->comment('Respuestas a los campos del tipo de solicitud');
            $table->json('fields')->comment('Copia de los campos del tipo al crear la solicitud');
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'request_type_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('requisitions');
    }
};
