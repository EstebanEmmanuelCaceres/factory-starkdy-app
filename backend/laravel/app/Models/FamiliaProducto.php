<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Familia de producto: agrupa productos equivalentes para estimar tiempos de producción.
 */
class FamiliaProducto extends Model
{
    protected $table = 'familias_producto';

    protected $fillable = ['nombre'];

    public function productos(): HasMany
    {
        return $this->hasMany(Producto::class, 'familia_id');
    }
}
