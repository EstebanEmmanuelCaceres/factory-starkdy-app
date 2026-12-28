<?php

namespace App\Console\Commands;

use App\Models\Pedido;
use App\Services\NotificacionService;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Genera notificaciones internas de `vencimiento_proximo` para pedidos activos
 * cuya `fecha_entrega` cae entre hoy y `hoy + dias` (inclusive).
 */
class NotificarVencimientosPedidos extends Command
{
    protected $signature = 'notificaciones:vencimientos
        {--dias= : Cantidad de días corridos de anticipación (default env NOTIFICACION_VENCIMIENTO_DIAS o 2)}
        {--dry-run : Muestra los pedidos alcanzados sin crear notificaciones}';

    protected $description = 'Notifica sobre pedidos activos próximos a su fecha de entrega.';

    public function __construct(
        private readonly NotificacionService $notificaciones
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $diasOption = $this->option('dias');
        $dias = ($diasOption !== null && $diasOption !== '')
            ? max(0, (int) $diasOption)
            : max(0, (int) env('NOTIFICACION_VENCIMIENTO_DIAS', 2));

        $dryRun = (bool) $this->option('dry-run');
        $tz = 'America/Argentina/Buenos_Aires';
        $hoy = Carbon::today($tz);
        $limite = $hoy->copy()->addDays($dias);

        $pedidos = Pedido::query()
            ->with(['cliente:id,nombre_cliente,nombre_empresa', 'ultimoEstado'])
            ->whereNotNull('fecha_entrega')
            ->whereDate('fecha_entrega', '>=', $hoy->toDateString())
            ->whereDate('fecha_entrega', '<=', $limite->toDateString())
            ->whereDoesntHave('ultimoEstado', function ($q) {
                $q->whereIn('estado', ['enviado', 'enviado_faltante', 'cancelado']);
            })
            ->orderBy('fecha_entrega')
            ->get();

        $evaluados = $pedidos->count();
        $enviadas = 0;
        $omitidas = 0;

        foreach ($pedidos as $pedido) {
            $fechaEntrega = Carbon::parse($pedido->fecha_entrega, $tz)->startOfDay();
            $diasRestantes = (int) $hoy->diffInDays($fechaEntrega, false);

            if ($dryRun) {
                $this->line(sprintf(
                    '[dry-run] Pedido %s (id=%d) vence el %s (%d día/s)',
                    $pedido->codigo,
                    $pedido->id,
                    $fechaEntrega->toDateString(),
                    $diasRestantes
                ));
                continue;
            }

            $notif = $this->notificaciones->notificarVencimientoProximo($pedido, $diasRestantes);
            if ($notif !== null) {
                $enviadas++;
            } else {
                $omitidas++;
            }
        }

        if ($dryRun) {
            $this->info("Dry-run completado: {$evaluados} pedido(s) en ventana de {$dias} día(s) ({$hoy->toDateString()} a {$limite->toDateString()}).");
        } else {
            $this->info("Vencimientos procesados: {$evaluados} evaluado(s), {$enviadas} notificación(es) creada(s), {$omitidas} omitida(s).");
        }

        return self::SUCCESS;
    }
}
