<?php

namespace App\Jobs;

use App\Services\WhatsappLeadService;
use Illuminate\Foundation\Bus\Dispatchable;

class ProcesarEventoWhatsapp
{
    use Dispatchable;

    public function __construct(public readonly int $eventoId)
    {
    }

    public function handle(WhatsappLeadService $service): void
    {
        $service->procesarPorId($this->eventoId);
    }
}
