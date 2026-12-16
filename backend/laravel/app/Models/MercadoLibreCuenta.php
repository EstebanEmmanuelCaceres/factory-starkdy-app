<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class MercadoLibreCuenta extends Model
{
    use HasFactory;

    protected $table = 'mercadolibre_cuentas';

    protected $fillable = [
        'ml_user_id',
        'nickname',
        'site_id',
        'access_token',
        'refresh_token',
        'expires_at',
        'scope',
        'activo',
        'ultimo_error',
    ];

    protected $hidden = [
        'access_token',
        'refresh_token',
    ];

    protected $casts = [
        'access_token' => 'encrypted',
        'refresh_token' => 'encrypted',
        'expires_at' => 'datetime',
        'activo' => 'boolean',
    ];

    public function scopeActivas(Builder $query): Builder
    {
        return $query->where('activo', true);
    }
}
