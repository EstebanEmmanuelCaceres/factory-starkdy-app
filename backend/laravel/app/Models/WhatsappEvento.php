<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WhatsappEvento extends Model
{
    protected $table = 'whatsapp_eventos';

    protected $fillable = [
        'wamid',
        'phone_number_id',
        'tipo',
        'payload',
        'procesado_at',
        'intentos',
        'error',
    ];

    protected $casts = [
        'payload' => 'array',
        'procesado_at' => 'datetime',
        'intentos' => 'integer',
    ];
}
