<?php

namespace App\Support;

final class PriceRounding
{
    public const MODE_UP = 'up';

    public const MODE_NEAREST = 'nearest';

    /** @var array<int, string> */
    public const STEPS = [
        0 => 'No redondear',
        1 => 'Sin centavos',
        5 => 'A $5',
        10 => 'A la decena',
        50 => 'A $50',
        100 => 'A la centena',
        500 => 'A $500',
        1000 => 'A $1.000',
    ];

    /** @var array<string, string> */
    public const MODES = [
        self::MODE_NEAREST => 'Al más cercano',
        self::MODE_UP => 'Siempre para arriba',
    ];

    public static function saleFromCost(
        float $cost,
        float $margin,
        float $step = 0,
        string $mode = self::MODE_UP,
    ): float {
        if ($cost <= 0) {
            return 0.0;
        }

        $sale = round($cost * (1 + $margin / 100), 2);

        return self::round($sale, $step, $mode);
    }

    public static function round(float $price, float $step, string $mode = self::MODE_UP): float
    {
        $price = round($price, 2);

        if ($price <= 0) {
            return 0.0;
        }

        if ($step < 0.01) {
            return $price;
        }

        $ratio = $price / $step;
        $nearest = round($ratio);

        // Ya es múltiplo exacto (con tolerancia de float): no moverlo.
        if (abs($ratio - $nearest) < 1e-9) {
            return round($nearest * $step, 2);
        }

        if ($mode === self::MODE_NEAREST) {
            return round($nearest * $step, 2);
        }

        return round(ceil($ratio) * $step, 2);
    }

    /**
     * "1690 pasa a 1700": el precio de antes y el que queda después.
     */
    public static function phrase(float $price, float $step, string $mode = self::MODE_NEAREST): string
    {
        $from = self::money($price);

        if ($step < 0.01) {
            return "{$from} queda igual";
        }

        $rounded = self::round($price, $step, $mode);

        if (abs($rounded - $price) < 0.01) {
            return "{$from} ya está redondo";
        }

        return "{$from} pasa a ".self::money($rounded);
    }

    /**
     * Cuando las dos formas dejan el mismo número, muestra otro precio
     * donde sí se nota la diferencia.
     */
    public static function modeHelp(float $price, float $step, string $mode = self::MODE_NEAREST): string
    {
        if ($step < 0.01) {
            return '';
        }

        $nearest = self::round($price, $step, self::MODE_NEAREST);
        $up = self::round($price, $step, self::MODE_UP);
        $line = self::phrase($price, $step, $mode).'.';

        if (abs($nearest - $up) >= 0.01) {
            return $line;
        }

        $other = round(floor($price / $step) * $step + ($step * 0.4), 2);
        $otherNearest = self::money(self::round($other, $step, self::MODE_NEAREST));
        $otherUp = self::money(self::round($other, $step, self::MODE_UP));

        return $line.' Con un precio como '.self::money($other).', al más cercano queda en '.$otherNearest.' y para arriba queda en '.$otherUp.'.';
    }

    public static function money(float $value): string
    {
        $formatted = number_format($value, 2, ',', '.');

        if (str_ends_with($formatted, ',00')) {
            $formatted = substr($formatted, 0, -3);
        }

        return '$'.$formatted;
    }

    public static function marginFromPrices(float $cost, float $sale): float
    {
        if ($cost <= 0) {
            return 0.0;
        }

        return round(($sale / $cost - 1) * 100, 2);
    }
}
