<?php

namespace App\Services\Produccion;

use Illuminate\Support\Str;

/**
 * Asigna una familia a un producto según su nombre.
 *
 * Las familias agrupan productos equivalentes o renombrados del catálogo para tener estimaciones de
 * tiempo con más pedidos. Las reglas salen de la planilla de estimación de tiempos (nov/dic 2026).
 * Solo se usa para productos sin familia: la familia se puede cambiar a mano desde Productos.
 */
class ClasificadorFamilia
{
    public const DTF = 'DTF UV / Stickers DTF';
    public const STARTER_PACK = 'Starter Pack';
    public const LLAVEROS_PREMIUM = 'Llaveros Premium';
    public const LLAVEROS_CINTA_15 = 'Llaveros Cinta 15cm / Promocionales';
    public const CUBREPATENTES = 'Cubrepatentes / Tapa Patentes';
    public const DOMES = 'Domes Autoadhesivos';
    public const MATES = 'Mates / Sets Materos';
    public const TERMOS = 'Termos / Vasos / Tazas / Botellas';
    public const CALCOS = 'Calcos / Stickers Vinilo / UV';
    public const OTROS = 'Otros Productos';
    public const PAPELERIA = 'Papelería';
    public const LLAVEROS_CINTA_40_45 = 'Llaveros Cinta 40/45cm';
    public const LAPICERAS = 'Lapiceras';
    public const OTROS_LLAVEROS = 'Otros Llaveros';
    public const BOLSAS = 'Bolsas / Mochilas';
    public const LLAVEROS_DOME = 'Llaveros con Dome';

    public const FAMILIAS = [
        self::DTF,
        self::STARTER_PACK,
        self::LLAVEROS_PREMIUM,
        self::LLAVEROS_CINTA_15,
        self::CUBREPATENTES,
        self::DOMES,
        self::MATES,
        self::TERMOS,
        self::CALCOS,
        self::OTROS,
        self::PAPELERIA,
        self::LLAVEROS_CINTA_40_45,
        self::LAPICERAS,
        self::OTROS_LLAVEROS,
        self::BOLSAS,
        self::LLAVEROS_DOME,
    ];

    /**
     * Reglas en orden: gana la primera que coincide. Cada regla es [familia, patrón regex sobre el
     * nombre en minúsculas y sin acentos].
     */
    private const REGLAS = [
        [self::STARTER_PACK, '/starter pack/'],
        [self::OTROS, '/dtf textil/'],
        [self::DTF, '/\bdtf\b/'],
        [self::CUBREPATENTES, '/patente/'],
        [self::LLAVEROS_DOME, '/llavero.*dome|dome.*llavero/'],
        [self::DOMES, '/\bdomes?\b/'],
        [self::LLAVEROS_PREMIUM, '/llavero.*premium|premium.*llavero/'],
        [self::LLAVEROS_CINTA_40_45, '/llavero.*cinta.*\b(40|45) ?cm/'],
        [self::LLAVEROS_CINTA_15, '/llavero.*(cinta.*15 ?cm|promocional)/'],
        [self::OTROS_LLAVEROS, '/llavero/'],
        [self::OTROS, '/kit asad|\bpack 3\b/'],
        [self::MATES, '/\bmat(e|es|ero|eros|era|eras)\b|yerbera/'],
        [self::TERMOS, '/termo|\bvasos?\b|\btazas?\b|botella/'],
        [self::LAPICERAS, '/lapicer/'],
        [self::CALCOS, '/calco|vinilo|sticker/'],
        [self::PAPELERIA, '/cuaderno|talonario|almanaque|calendario|carpeta|\bsobres?\b/'],
        [self::BOLSAS, '/\bbolsas?\b|mochila/'],
    ];

    public static function clasificar(?string $nombre): string
    {
        $texto = Str::lower(Str::ascii((string) $nombre));

        foreach (self::REGLAS as [$familia, $patron]) {
            if (preg_match($patron, $texto)) {
                return $familia;
            }
        }

        return self::OTROS;
    }
}
