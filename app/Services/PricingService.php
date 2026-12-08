<?php

namespace App\Services;

use App\Models\Inventario;
use App\Models\Setting;

class PricingService
{
    public const IVA_RATE = 0.16;

    /**
     * Resuelve la tasa BCV aplicable para un artículo de inventario.
     */
    public function resolveRate(Inventario $item, float $officialFallback = 0.0): float
    {
        $itemRate = (float) ($item->tasa_bcv ?? 0);
        if ($itemRate > 0) {
            return $itemRate;
        }

        $containerRate = ($item->relationLoaded('container') ? $item->container : $item->container()->first())?->tasa_bcv;
        if ($containerRate && (float) $containerRate > 0) {
            return (float) $containerRate;
        }

        if ((float) ($item->costo ?? 0) > 0 && (float) ($item->costo_importacion_unitario ?? 0) > 0) {
            return (float) $item->costo_importacion_unitario / (float) $item->costo;
        }

        return $officialFallback > 0 ? $officialFallback : 0.0;
    }

    /**
     * Resuelve el prorrateo en Bs aplicable al artículo, protegiendo cámaras y cajas
     * de heredar automáticamente el prorrateo general de motores del contenedor.
     */
    public function resolveProrrateoBs(Inventario $item): float
    {
        if ($item->prorrateo_gastos !== null && $item->prorrateo_gastos !== '') {
            return (float) $item->prorrateo_gastos;
        }

        if ($item->is_camara || $item->is_caja) {
            return 0.0;
        }

        $container = $item->relationLoaded('container') ? $item->container : $item->container()->first();
        return (float) ($container?->prorrateo_gastos ?? 0);
    }

    /**
     * Calcula el costo de taller facturable y CONCILIADO en Bolívares.
     * Evita N+1 cuando maintenances.items viene precargado.
     */
    public function resolveWorkshopCostBs(Inventario $item): float
    {
        $maintenances = $item->relationLoaded('maintenances')
            ? $item->maintenances
            : $item->maintenances()->with('items')->get();

        $total = 0.0;
        foreach ($maintenances as $maintenance) {
            if ($maintenance->relationLoaded('items')) {
                $total += (float) $maintenance->items
                    ->where('document_type', 'FACTURA')
                    ->where('status', 'CONCILIADO')
                    ->sum('base_imponible');
            } else {
                $total += (float) $maintenance->items()
                    ->where('document_type', 'FACTURA')
                    ->where('status', 'CONCILIADO')
                    ->sum('base_imponible');
            }
        }

        return round($total, 2);
    }

    /**
     * Resuelve el porcentaje de utilidad aplicable (ítem -> contenedor -> setting global).
     */
    public function resolveUtilityPercent(Inventario $item): float
    {
        if ($item->porcentaje_utilidad !== null && $item->porcentaje_utilidad !== '') {
            return (float) $item->porcentaje_utilidad;
        }

        $container = $item->relationLoaded('container') ? $item->container : $item->container()->first();
        if ($container && $container->porcentaje_utilidad !== null && $container->porcentaje_utilidad !== '') {
            return (float) $container->porcentaje_utilidad;
        }

        return (float) Setting::get('utility_percentage', 20);
    }

    /**
     * Calcula la estructura completa de costos y facturación declarada para un artículo.
     */
    public function calculateStructure(Inventario $item, float $officialFallbackRate = 0.0): array
    {
        $tasa = $this->resolveRate($item, $officialFallbackRate);
        $costoBs = (float) ($item->costo_importacion_unitario ?? 0);
        $costoUsd = (float) ($item->costo ?? 0);

        if ($costoUsd <= 0 && $costoBs > 0 && $tasa > 0) {
            $costoUsd = round($costoBs / $tasa, 2);
        } elseif ($costoBs <= 0 && $costoUsd > 0 && $tasa > 0) {
            $costoBs = round($costoUsd * $tasa, 2);
        }

        $prorrateoBs = $this->resolveProrrateoBs($item);
        $costoTallerBs = $this->resolveWorkshopCostBs($item);
        $costoLandedBs = round($costoBs + $prorrateoBs + $costoTallerBs, 2);

        $utilidadPercent = $this->resolveUtilityPercent($item);
        $calculatedBigBs = round($costoLandedBs * (1 + ($utilidadPercent / 100)), 2);

        $storedPrice = (float) ($item->price ?? 0);
        $baseImponibleBs = $storedPrice > 0 ? round($storedPrice, 2) : $calculatedBigBs;
        $baseImponibleUsd = $tasa > 0 ? round($baseImponibleBs / $tasa, 2) : 0.0;

        $ivaBs = round($baseImponibleBs * self::IVA_RATE, 2);
        $ivaUsd = $tasa > 0 ? round($ivaBs / $tasa, 2) : 0.0;

        $precioConIvaBs = round($baseImponibleBs + $ivaBs, 2);
        $storedSaleUsd = (float) ($item->price_sale ?? 0);
        $precioVentaUsd = $storedSaleUsd > 0
            ? round($storedSaleUsd, 2)
            : ($tasa > 0 ? round($precioConIvaBs / $tasa, 2) : 0.0);

        return [
            'tasa_bcv' => $tasa,
            'costo_usd' => $costoUsd,
            'costo_bs' => $costoBs,
            'prorrateo_bs' => $prorrateoBs,
            'costo_taller_bs' => $costoTallerBs,
            'costo_landed_bs' => $costoLandedBs,
            'utilidad_percent' => $utilidadPercent,
            'calculated_big_bs' => $calculatedBigBs,
            'base_imponible_bs' => $baseImponibleBs,
            'base_imponible_usd' => $baseImponibleUsd,
            'iva_bs' => $ivaBs,
            'iva_usd' => $ivaUsd,
            'precio_con_iva_bs' => $precioConIvaBs,
            'precio_venta_usd' => $precioVentaUsd,
        ];
    }

    /**
     * Calcula la Base Imponible declarada en USD para la pantalla de facturación,
     * evitando el doble conteo del costo de taller cuando `price` ya lo incorpora.
     */
    public function calculateDeclaredUsdForBilling(Inventario $item, float $todayRate = 0.0): float
    {
        $savedRate = $this->resolveRate($item, 0.0);
        $effectiveRate = $savedRate > 0 ? $savedRate : $todayRate;
        $storedPrice = (float) ($item->price ?? 0);

        if ($storedPrice > 0 && $effectiveRate > 0) {
            return round($storedPrice / $effectiveRate, 2);
        }

        $structure = $this->calculateStructure($item, $todayRate);
        if ($structure['base_imponible_bs'] > 0 && $effectiveRate > 0) {
            return round($structure['base_imponible_bs'] / $effectiveRate, 2);
        }

        return round($structure['costo_usd'], 2);
    }
}
