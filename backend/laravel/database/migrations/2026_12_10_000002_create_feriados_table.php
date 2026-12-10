<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Feriados nacionales: no cuentan como días hábiles en los tiempos de producción.
 * Se cargan los feriados de 2026 (inamovibles y trasladables ya movidos) y los inamovibles de 2027.
 * Los días no laborables con fines turísticos no se cargan porque la fábrica trabaja esos días.
 * Los trasladables de 2027 hay que agregarlos cuando se publiquen.
 */
return new class extends Migration
{
    private const FERIADOS = [
        ['2026-01-01', 'Año Nuevo'],
        ['2026-02-16', 'Carnaval'],
        ['2026-02-17', 'Carnaval'],
        ['2026-03-24', 'Día Nacional de la Memoria por la Verdad y la Justicia'],
        ['2026-04-02', 'Día del Veterano y de los Caídos en la Guerra de Malvinas'],
        ['2026-04-03', 'Viernes Santo'],
        ['2026-05-01', 'Día del Trabajador'],
        ['2026-05-25', 'Día de la Revolución de Mayo'],
        ['2026-06-15', 'Paso a la Inmortalidad del Gral. Martín Miguel de Güemes'],
        ['2026-06-20', 'Paso a la Inmortalidad del Gral. Manuel Belgrano'],
        ['2026-07-09', 'Día de la Independencia'],
        ['2026-08-17', 'Paso a la Inmortalidad del Gral. José de San Martín'],
        ['2026-10-12', 'Día del Respeto a la Diversidad Cultural'],
        ['2026-11-23', 'Día de la Soberanía Nacional'],
        ['2026-12-08', 'Inmaculada Concepción de María'],
        ['2026-12-25', 'Navidad'],
        ['2027-01-01', 'Año Nuevo'],
        ['2027-02-08', 'Carnaval'],
        ['2027-02-09', 'Carnaval'],
        ['2027-03-24', 'Día Nacional de la Memoria por la Verdad y la Justicia'],
        ['2027-03-26', 'Viernes Santo'],
        ['2027-04-02', 'Día del Veterano y de los Caídos en la Guerra de Malvinas'],
        ['2027-05-01', 'Día del Trabajador'],
        ['2027-05-25', 'Día de la Revolución de Mayo'],
        ['2027-06-20', 'Paso a la Inmortalidad del Gral. Manuel Belgrano'],
        ['2027-07-09', 'Día de la Independencia'],
        ['2027-12-08', 'Inmaculada Concepción de María'],
        ['2027-12-25', 'Navidad'],
    ];

    public function up(): void
    {
        Schema::create('feriados', function (Blueprint $table) {
            $table->id();
            $table->date('fecha')->unique();
            $table->string('descripcion', 150);
            $table->timestamps();
        });

        $ahora = now();
        DB::table('feriados')->insert(array_map(fn(array $f) => [
            'fecha' => $f[0],
            'descripcion' => $f[1],
            'created_at' => $ahora,
            'updated_at' => $ahora,
        ], self::FERIADOS));
    }

    public function down(): void
    {
        Schema::dropIfExists('feriados');
    }
};
