<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Feriado nacional: no cuenta como día hábil en los tiempos de producción.
 */
class Feriado extends Model
{
    protected $table = 'feriados';

    protected $fillable = ['fecha', 'descripcion'];

    protected $casts = [
        'fecha' => 'date',
    ];
}
