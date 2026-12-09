<?php

namespace App\Services;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

class TelefonoNormalizer
{
    public const REGION_DEFECTO = 'AR';

    /**
     * Normaliza un teléfono a formato E.164 (ej: +5491112345678 para móviles AR).
     * Retorna null si el valor está vacío o no corresponde a un número válido.
     */
    public static function normalizar(?string $telefono): ?string
    {
        if ($telefono === null) {
            return null;
        }

        $limpio = trim($telefono);
        if ($limpio === '') {
            return null;
        }

        // Rechazar textos con letras (evita conversiones vanity de libphonenumber)
        if (preg_match('/[a-zA-Z]/', $limpio) === 1) {
            return null;
        }

        $soloDigitos = preg_replace('/\D+/', '', $limpio) ?? '';
        if (strlen($soloDigitos) < 7) {
            return null;
        }

        $candidato = $limpio;

        // Regla wa_id / formato internacional AR sin '+':
        // - 549 + 10 dígitos -> +549...
        // - 54 + 10 dígitos sin el 9 (no 800/810) -> insertar el 9 (+549...)
        if (!str_starts_with($limpio, '+')) {
            if (preg_match('/^549(\d{10})$/', $soloDigitos) === 1) {
                $candidato = '+' . $soloDigitos;
            } elseif (preg_match('/^54(\d{10})$/', $soloDigitos, $m) === 1 && !preg_match('/^(9|800|810)/', $m[1])) {
                $candidato = '+549' . $m[1];
            }
        }

        $util = PhoneNumberUtil::getInstance();

        try {
            $parsed = $util->parse($candidato, self::REGION_DEFECTO);
        } catch (NumberParseException) {
            return null;
        }

        // Si resultó un número argentino:
        // - 10 dígitos sin el 9 (ej. "11 1234-5678", "(351) 123-4567", "+54 11 1234-5678"):
        //   normalizar a móvil AR (+549...) para unificar con wa_id de WhatsApp.
        // - 11 dígitos comenzando con 9 (móvil AR, ej. "0351 15 123-4567"): aceptar si es posible en AR.
        if ($parsed->getCountryCode() === 54) {
            $nacional = (string) $parsed->getNationalNumber();

            if (strlen($nacional) === 10 && !preg_match('/^(9|800|810)/', $nacional)) {
                try {
                    $movilAr = $util->parse('+549' . $nacional, self::REGION_DEFECTO);
                    if ($util->isValidNumber($movilAr) || $util->isPossibleNumber($movilAr)) {
                        return $util->format($movilAr, PhoneNumberFormat::E164);
                    }
                } catch (NumberParseException) {
                    // Continuar con la validación estándar
                }
            }

            if ($util->isValidNumber($parsed)) {
                return $util->format($parsed, PhoneNumberFormat::E164);
            }

            if (strlen($nacional) === 11 && str_starts_with($nacional, '9') && $util->isPossibleNumber($parsed)) {
                return $util->format($parsed, PhoneNumberFormat::E164);
            }

            return null;
        }

        if (!$util->isValidNumber($parsed)) {
            return null;
        }

        return $util->format($parsed, PhoneNumberFormat::E164);
    }
}
