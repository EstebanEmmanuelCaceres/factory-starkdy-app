<?php

namespace App\Mcp\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Ejecuta consultas con la base en modo solo lectura: si algo intenta escribir, lo rechaza la base.
 */
final class SoloLectura
{
    private const TIEMPO_MAXIMO = '15s';

    /**
     * @template T
     *
     * @param Closure(): T $consulta
     * @return T
     */
    public static function ejecutar(Closure $consulta): mixed
    {
        $conexion = DB::connection();

        return match ($conexion->getDriverName()) {
            'pgsql' => $conexion->transaction(function () use ($conexion, $consulta) {
                $conexion->statement('SET TRANSACTION READ ONLY');
                $conexion->statement("SET LOCAL statement_timeout = '" . self::TIEMPO_MAXIMO . "'");

                return $consulta();
            }),
            'sqlite' => self::enSqlite($consulta), // la base de los tests
            default => throw new RuntimeException('El MCP no sabe forzar solo lectura en esta base de datos.'),
        };
    }

    private static function enSqlite(Closure $consulta): mixed
    {
        DB::statement('PRAGMA query_only = ON');
        try {
            return $consulta();
        } finally {
            DB::statement('PRAGMA query_only = OFF');
        }
    }
}
