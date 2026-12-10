<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MetaInsightDiario extends Model
{
    protected $table = 'meta_insights_diarios';

    protected $fillable = [
        'fecha',
        'meta_ad_id',
        'gasto',
        'moneda',
        'impresiones',
        'clics',
        'conversaciones_iniciadas',
    ];

    protected function casts(): array
    {
        return [
            'fecha' => 'date',
            'gasto' => 'decimal:2',
            'impresiones' => 'integer',
            'clics' => 'integer',
            'conversaciones_iniciadas' => 'integer',
        ];
    }

    public function anuncio(): BelongsTo
    {
        return $this->belongsTo(MetaAnuncio::class, 'meta_ad_id', 'id');
    }
}
