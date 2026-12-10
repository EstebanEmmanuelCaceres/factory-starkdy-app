<?php

namespace App\Services\Produccion;

use App\Models\Feriado;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Cuentas de días hábiles para los tiempos de producción.
 *
 * Día hábil: de lunes a viernes, sin los feriados de la tabla `feriados`.
 * Las fechas se pasan a la hora de Argentina antes de mirar qué día son (la base guarda en UTC).
 */
class DiasHabiles
{
    public const TZ = 'America/Argentina/Buenos_Aires';

    /** @var array<string, true>|null fechas Y-m-d de los feriados */
    private ?array $feriados = null;

    /**
     * Fecha/hora en la zona de Argentina. Los strings de la base se leen como hora de la app (UTC).
     */
    public function local(CarbonInterface|string|null $fecha): ?CarbonImmutable
    {
        if ($fecha === null || $fecha === '') {
            return null;
        }

        $carbon = $fecha instanceof CarbonInterface
            ? CarbonImmutable::instance($fecha)
            : CarbonImmutable::parse($fecha, config('app.timezone'));

        return $carbon->setTimezone(self::TZ);
    }

    public function hoy(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TZ);
    }

    public function esHabil(CarbonInterface $fecha): bool
    {
        $local = $this->local($fecha);

        return !$local->isWeekend() && !isset($this->feriados()[$local->toDateString()]);
    }

    /**
     * Días hábiles entre dos fechas: cuenta los días hábiles después de $desde hasta $hasta inclusive
     * (mismo criterio que la planilla). Mismo día = 0. Si $hasta es anterior, el resultado es negativo.
     */
    public function entre(CarbonInterface $desde, CarbonInterface $hasta): int
    {
        $a = $this->local($desde)->startOfDay();
        $b = $this->local($hasta)->startOfDay();

        if ($b->lessThan($a)) {
            return -$this->entre($b, $a);
        }

        $dias = 0;
        for ($d = $a->addDay(); $d->lessThanOrEqualTo($b); $d = $d->addDay()) {
            if ($this->esHabil($d)) {
                $dias++;
            }
        }

        return $dias;
    }

    /**
     * Fecha que resulta de sumar N días hábiles a una fecha (al inicio del día, hora de Argentina).
     */
    public function sumar(CarbonInterface $desde, int $dias): CarbonImmutable
    {
        $d = $this->local($desde)->startOfDay();
        while ($dias > 0) {
            $d = $d->addDay();
            if ($this->esHabil($d)) {
                $dias--;
            }
        }

        return $d;
    }

    /**
     * Duración en días hábiles con decimales: solo cuenta el tiempo que cae en días hábiles
     * (24 h por día hábil). Sirve para medir etapas que duran horas.
     */
    public function fraccion(CarbonInterface $desde, CarbonInterface $hasta): float
    {
        $a = $this->local($desde);
        $b = $this->local($hasta);
        if ($b->lessThanOrEqualTo($a)) {
            return 0.0;
        }

        $segundos = 0;
        for ($dia = $a->startOfDay(); $dia->lessThan($b); $dia = $dia->addDay()) {
            if (!$this->esHabil($dia)) {
                continue;
            }
            $inicio = $a->greaterThan($dia) ? $a : $dia;
            $finDia = $dia->addDay();
            $fin = $b->lessThan($finDia) ? $b : $finDia;
            $segundos += max(0, $fin->getTimestamp() - $inicio->getTimestamp());
        }

        return $segundos / 86400;
    }

    /**
     * @return array<string, true>
     */
    private function feriados(): array
    {
        if ($this->feriados === null) {
            $this->feriados = Feriado::query()->pluck('fecha')
                ->mapWithKeys(fn($fecha) => [CarbonImmutable::parse($fecha)->toDateString() => true])
                ->all();
        }

        return $this->feriados;
    }
}
