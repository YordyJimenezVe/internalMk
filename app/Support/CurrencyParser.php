<?php

namespace App\Support;

class CurrencyParser
{
    /**
     * Normaliza un monto numérico desde formatos venezolanos (1.500,00 / 1.500) o
     * estadounidenses (1,500.00 / 150.5) a una cadena numérica estándar con punto decimal.
     *
     * @param  mixed  $value
     * @param  bool   $allowThousandsDot  Si es true, interpreta un único punto seguido de exactamente 3 dígitos (ej. "1.500") como separador de miles.
     * @return string|null
     */
    public static function clean($value, bool $allowThousandsDot = true): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }

        // Quitar símbolos de moneda y espacios
        $str = str_ireplace(['$', 'bs.', 'bs', 'usd', ' '], '', $raw);
        $str = preg_replace('/[^\d.,-]/', '', $str);

        if ($str === '' || $str === '-') {
            return null;
        }

        $hasDot = str_contains($str, '.');
        $hasComma = str_contains($str, ',');

        if ($hasDot && $hasComma) {
            $lastDot = strrpos($str, '.');
            $lastComma = strrpos($str, ',');
            if ($lastDot > $lastComma) {
                // Formato US: 1,234.56
                $str = str_replace(',', '', $str);
            } else {
                // Formato VE/ES: 1.234,56
                $str = str_replace('.', '', $str);
                $str = str_replace(',', '.', $str);
            }
        } elseif ($hasComma) {
            if (substr_count($str, ',') > 1) {
                // Múltiples comas => separadores de miles (1,234,567)
                $str = str_replace(',', '', $str);
            } elseif ($allowThousandsDot && preg_match('/^-?\d{1,3},\d{3}$/', $str)) {
                // Ej: "1,500"
                $str = str_replace(',', '', $str);
            } else {
                // Coma decimal: "150,5" / "150,50" / "935,4319"
                $str = str_replace(',', '.', $str);
            }
        } elseif ($hasDot) {
            if (substr_count($str, '.') > 1) {
                // Múltiples puntos => separadores de miles (1.234.567)
                $str = str_replace('.', '', $str);
            } elseif ($allowThousandsDot && preg_match('/^-?\d{1,3}\.\d{3}$/', $str)) {
                // Ej: "1.500", "2.500", "1.200" (miles en formato VE)
                $str = str_replace('.', '', $str);
            }
            // De lo contrario, conservar el punto como decimal (ej. "150.5", "150.50", "935.4319")
        }

        return is_numeric($str) ? $str : null;
    }

    /**
     * Parsea un valor monetario directamente a float (0.0 si es vacío o inválido).
     */
    public static function toFloat($value, bool $allowThousandsDot = true): float
    {
        $cleaned = self::clean($value, $allowThousandsDot);
        return $cleaned !== null ? (float) $cleaned : 0.0;
    }
}
