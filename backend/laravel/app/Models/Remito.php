<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Remito en PDF de un pedido completado. Se genera una sola vez; el archivo queda en el disco privado.
 */
class Remito extends Model
{
    protected $table = 'remitos';

    protected $fillable = ['pedido_id', 'ruta', 'generado_por'];

    public function pedido(): BelongsTo
    {
        return $this->belongsTo(Pedido::class, 'pedido_id');
    }

    public function generadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generado_por');
    }
}
