<?php

namespace Tests\Unit;

use App\Services\TelefonoNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TelefonoNormalizerTest extends TestCase
{
    #[DataProvider('casosNormalizacion')]
    public function test_normaliza_telefonos_a_e164(?string $entrada, ?string $esperado): void
    {
        $this->assertSame($esperado, TelefonoNormalizer::normalizar($entrada));
    }

    public static function casosNormalizacion(): array
    {
        return [
            'caba con 0 y 15' => ['011 15-1234-5678', '+5491112345678'],
            'caba sin 0 ni 15' => ['11 1234-5678', '+5491112345678'],
            'caba e164 con espacios' => ['+54 9 11 1234 5678', '+5491112345678'],
            'wa_id ar completo' => ['5491112345678', '+5491112345678'],
            'wa_id ar sin el 9' => ['541112345678', '+5491112345678'],
            'cordoba con 0 y 15' => ['0351 15 123-4567', '+5493511234567'],
            'caba con parentesis y guiones' => ['(011) 15-1234-5678', '+5491112345678'],
            'cordoba con parentesis sin 15' => ['(351) 123-4567', '+5493511234567'],
            'internacional ar sin 9' => ['+54 11 1234-5678', '+5491112345678'],
            'internacional uruguay' => ['+598 99 123 456', '+59899123456'],
            'invalido texto' => ['Sin teléfono', null],
            'invalido vacio' => ['', null],
            'invalido null' => [null, null],
            'invalido corto' => ['123', null],
            'invalido guiones' => ['---', null],
        ];
    }
}
