<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Respaldo de ventas de Tiendanube → pedidos cada 30 min (webhooks activos en tiempo real)
Schedule::command('tiendanube:sincronizar')
    ->everyThirtyMinutes()
    ->withoutOverlapping(10)
    ->when(fn () => config('services.tiendanube.store_id') && config('services.tiendanube.access_token'));

// Catálogo de Tiendanube → productos y variantes (1 vez al día a las 12:00 hora Argentina, sin --reemplazar)
Schedule::command('tiendanube:sincronizar-productos')
    ->dailyAt('12:00')
    ->timezone('America/Argentina/Buenos_Aires')
    ->withoutOverlapping(30)
    ->runInBackground()
    ->when(fn () => config('services.tiendanube.store_id') && config('services.tiendanube.access_token'));

// Reproceso de eventos de WhatsApp pendientes (sin worker de colas)
Schedule::command('whatsapp:reprocesar')
    ->everyFifteenMinutes()
    ->withoutOverlapping();

// Sincronización de catálogo de anuncios e insights de Meta Marketing API
Schedule::command('meta:sincronizar-anuncios')
    ->dailyAt('05:30')
    ->timezone('America/Argentina/Buenos_Aires')
    ->withoutOverlapping(30)
    ->when(fn () => config('services.meta.system_user_token') && config('services.meta.ad_account_id'));

Schedule::command('meta:sincronizar-insights')
    ->dailyAt('06:00')
    ->timezone('America/Argentina/Buenos_Aires')
    ->withoutOverlapping(30)
    ->when(fn () => config('services.meta.system_user_token') && config('services.meta.ad_account_id'));
