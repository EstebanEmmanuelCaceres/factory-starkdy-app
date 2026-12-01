<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Combinación específica de atributos de un Producto con su precio exacto, SKU, stock
 * e identificador de variante en Tiendanube.
 */
class ProductoVariante extends Model
{
    use HasFactory;

    protected $table = 'producto_variantes';

    protected $fillable = [
        'producto_id',
        'tiendanube_variant_id',
        'sku',
        'valores',
        'precio',
        'precio_promocional',
        'stock',
        'activo',
    ];

    protected function casts(): array
    {
        return [
            'producto_id' => 'integer',
            // Objeto {clave: valor}; se serializa {} aunque esté vacío
            'valores' => 'object',
            'precio' => 'float',
            'precio_promocional' => 'float',
            'stock' => 'integer',
            'activo' => 'boolean',
        ];
    }

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class, 'producto_id');
    }
}
