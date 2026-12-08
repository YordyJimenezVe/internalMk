<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\Container;

/**
 * Controlador para la gestión de Contenedores de Importación.
 * 
 * Centraliza la administración de los lotes de importación, permitiendo registrar
 * nuevos contenedores, editar sus especificaciones y distribuir de forma prorrateada
 * los costos generales de importación entre todos los artículos asociados.
 */
class ContainersController extends Controller
{
    /**
     * Muestra el listado de contenedores con filtros de búsqueda, ordenación y paginación.
     *
     * @param  \Illuminate\Http\Request  $request  Petición HTTP con filtros y dirección de ordenación.
     * @return \Inertia\Response
     */
    public function index(Request $request)
    {
        $search = $request->input('search');
        // Clean barcode scanner mapping (apostrophe to hyphen) immediately
        $searchCleaned = $search ? str_replace("'", "-", $search) : '';
        
        $user = auth()->user();
        $isMechanic = $user && $user->hasAnyRole(['MECANICO', 'Tecnico', 'Mecanico', 'TECNICO']);

        // --- Smart Redirect Logic (Global) ---
        if ($searchCleaned) {
            $partida = null;
            if (str_contains($searchCleaned, '-') || (strlen($searchCleaned) >= 4 && !is_numeric($searchCleaned))) {
                // 1. Try exact match on codInv
                $partida = \App\Models\Inventario::where('codInv', $searchCleaned)->first();
                
                // 2. Try matching container code and inventory code (e.g. CXDU-15 -> container CXDU, codInv 15)
                if (!$partida && str_contains($searchCleaned, '-')) {
                    $lastDashPos = strrpos($searchCleaned, '-');
                    $containerPart = substr($searchCleaned, 0, $lastDashPos);
                    $codInvPart = substr($searchCleaned, $lastDashPos + 1);
                    
                    $partida = \App\Models\Inventario::where('codInv', $codInvPart)
                        ->whereHas('container', function($q) use ($containerPart) {
                            $q->where('cod', 'LIKE', $containerPart . '%');
                        })->first();
                        
                    if (!$partida) {
                        $partida = \App\Models\Inventario::where('codInv', $codInvPart)->first();
                    }
                }
            }
            
            if ($partida) {
                if ($isMechanic) {
                    return app(\App\Http\Controllers\ScanController::class)->directToMaintenance($partida->id);
                }
                return redirect()->route('showInventario', $partida->id);
            }
        }
        $sort = $request->input('sort', 'created_at');
        $direction = strtolower((string) $request->input('direction', 'desc')) === 'asc' ? 'asc' : 'desc';

        $containers = Container::query()
            ->withCount([
                'items as motores_registered' => function ($q) {
                    $q->where('tipo', 'LIKE', '%MOTOR%');
                },
                'items as cajas_registered' => function ($q) {
                    $q->where('tipo', 'LIKE', '%CAJA%');
                },
                'items as camaras_registered' => function ($q) {
                    $q->where(function ($c) {
                        $c->where('tipo', 'LIKE', '%CÁMARA%')
                          ->orWhere('tipo', 'LIKE', '%CAMARA%');
                    });
                },
                'items as accesorios_registered' => function ($q) {
                    $q->where('tipo', 'AUTOPARTE');
                },
                'items as total_registered'
            ])
            ->when($searchCleaned, function ($query, $searchCleaned) {
                $query->where(function ($q) use ($searchCleaned) {
                    $q->where('expediente', 'like', "%{$searchCleaned}%")
                      ->orWhere('cod', 'like', "%{$searchCleaned}%")
                      ->orWhere('fecha', 'like', "%{$searchCleaned}%")
                      ->orWhere('hora', 'like', "%{$searchCleaned}%")
                      ->orWhere('motores', 'like', "%{$searchCleaned}%")
                      ->orWhere('cajas', 'like', "%{$searchCleaned}%")
                      ->orWhere('camaras', 'like', "%{$searchCleaned}%")
                      ->orWhere('accesorios', 'like', "%{$searchCleaned}%")
                      ->orWhereRaw('(motores + cajas + camaras + accesorios) LIKE ?', ["%{$searchCleaned}%"]);

                    // Try to convert DD/MM/YYYY or DD-MM-YYYY to YYYY-MM-DD
                    if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})$/', $searchCleaned, $matches)) {
                        $dateSearch = sprintf('%04d-%02d-%02d', $matches[3], $matches[2], $matches[1]);
                        $q->orWhere('fecha', 'like', "%{$dateSearch}%");
                    }
                    // Try to convert MM/YYYY or MM-YYYY to YYYY-MM
                    elseif (preg_match('/^(\d{1,2})[\/\-](\d{4})$/', $searchCleaned, $matches)) {
                        $dateSearch = sprintf('%04d-%02d', $matches[2], $matches[1]);
                        $q->orWhere('fecha', 'like', "%{$dateSearch}%");
                    }
                    // Try to convert DD/MM or DD-MM to -MM-DD
                    elseif (preg_match('/^(\d{1,2})[\/\-](\d{1,2})$/', $searchCleaned, $matches)) {
                        $dateSearch = sprintf('-%02d-%02d', $matches[2], $matches[1]);
                        $q->orWhere('fecha', 'like', "%{$dateSearch}%");
                    }
                });
            })
            ->when($sort === 'total', function ($query) use ($direction) {
                $query->orderByRaw('(motores + cajas + camaras + accesorios) ' . $direction);
            }, function ($query) use ($sort, $direction) {
                $allowed = ['cod', 'expediente', 'fecha', 'hora', 'motores', 'cajas', 'camaras', 'accesorios', 'created_at'];
                $sortBy = in_array($sort, $allowed) ? $sort : 'created_at';
                $query->orderBy($sortBy, $direction);
            })
            ->paginate(10)
            ->withQueryString();

        return inertia('Container/Index', [
            'containers' => $containers,
            'filters' => $request->only(['search', 'sort', 'direction']),
        ]);
    }

    /**
     * Muestra el formulario para crear un nuevo contenedor.
     *
     * @return \Inertia\Response
     */
    public function create()
    {
        return inertia('Container/Create');
    }

    /**
     * Almacena un nuevo contenedor y recalcula el prorrateo de costos.
     *
     * @param  \Illuminate\Http\Request  $request  Petición HTTP con los datos de creación.
     * @return \Illuminate\Http\RedirectResponse
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'cod' => 'required|string|max:255',
            'expediente' => 'nullable|string|max:255',
            'fecha' => 'nullable|date',
            'hora' => 'nullable|string|max:50',
            'motores' => 'nullable|integer|min:0',
            'cajas' => 'nullable|integer|min:0',
            'camaras' => 'nullable|integer|min:0',
            'accesorios' => 'nullable|integer|min:0',
            'costo_importacion_general' => 'nullable|numeric|min:0',
            'tasa_bcv' => 'nullable|numeric|min:0',
            'prorrateo_gastos' => 'nullable|numeric|min:0',
            'porcentaje_utilidad' => 'nullable|numeric|min:0|max:500',
            'aplicar_costos' => 'nullable|boolean',
        ]);

        DB::transaction(function () use ($validated) {
            $container = new Container();
            $container->fill($validated);
            $container->save();

            if ($container->expediente) {
                $items = \App\Models\Inventario::with('maintenances.items')
                    ->where('expediente', $container->expediente)
                    ->whereNull('container_id')
                    ->get();
                $this->propagateCostsToItems($container, $items);
            }
        });

        return redirect()->route('container');
    }

    /**
     * Muestra los detalles y estadísticas financieras de un contenedor específico.
     *
     * @param  string  $id  Identificador único del contenedor.
     * @return \Inertia\Response
     */
    public function show(string $id)
    {
        $container = Container::findOrFail($id);

        // Items registered for this container
        $items = \App\Models\Inventario::where('container_id', $id)
            ->with([
                'maintenances' => function ($q) {
                    $q->orderBy('created_at', 'desc');
                }
            ])
            ->get();

        $totalExpected = ($container->motores ?? 0) + ($container->cajas ?? 0) + ($container->camaras ?? 0) + ($container->accesorios ?? 0);
        $totalRegistered = $items->count();

        $notLoadedCount = max(0, $totalExpected - $totalRegistered);

        $soldItems = $items->where('status', 'VENDIDO');
        $soldCount = $soldItems->count();

        // An item is in maintenance if it has at least one maintenance record and its not finished
        // We'll check the latest maintenance record status
        $inMaintenanceCount = 0;
        $availableCount = 0;

        foreach ($items as $item) {
            if ($item->status === 'VENDIDO')
                continue;

            $latestMaintenance = $item->maintenances->first();
            if ($latestMaintenance && $latestMaintenance->status !== 'TERMINADO') {
                $inMaintenanceCount++;
            } else {
                if ($item->status === 'DISPONIBLE') {
                    $availableCount++;
                }
            }
        }

        // Financials (todo normalizado en USD para evitar mezclar USD + Bs.)
        $latestBcvRate = (float) (\App\Models\ExchangeRate::where('source', 'BCV')->latest()->value('rate') ?? 0);
        $containerRate = (float) ($container->tasa_bcv ?? 0);
        $totalSoldPrice = (float) $soldItems->sum(fn ($item) => (float) ($item->price_sale ?? 0));
        $totalCostSold = (float) $soldItems->sum(function ($item) use ($containerRate, $latestBcvRate) {
            $rate = ((float) ($item->tasa_bcv ?? 0) > 0)
                ? (float) $item->tasa_bcv
                : ($containerRate > 0 ? $containerRate : $latestBcvRate);

            $costoUsd = (float) ($item->costo ?? 0);
            if ($costoUsd <= 0 && (float) ($item->costo_importacion_unitario ?? 0) > 0 && $rate > 0) {
                $costoUsd = (float) $item->costo_importacion_unitario / $rate;
            }

            $prorrateoUsd = ($rate > 0 && (float) ($item->prorrateo_gastos ?? 0) > 0)
                ? ((float) $item->prorrateo_gastos / $rate)
                : 0.0;
            $tallerUsd = ($rate > 0 && (float) $item->costo_taller > 0)
                ? ((float) $item->costo_taller / $rate)
                : 0.0;

            return $costoUsd + $prorrateoUsd + $tallerUsd;
        });
        $totalCostSold = round($totalCostSold, 2);
        $profit = round($totalSoldPrice - $totalCostSold, 2);

        // Percentages (relative to expected total)
        $stats = [
            'total_expected' => $totalExpected,
            'registered' => $totalRegistered,
            'available' => [
                'count' => $availableCount,
                'percentage' => $totalExpected > 0 ? round(($availableCount / $totalExpected) * 100, 2) : 0
            ],
            'maintenance' => [
                'count' => $inMaintenanceCount,
                'percentage' => $totalExpected > 0 ? round(($inMaintenanceCount / $totalExpected) * 100, 2) : 0
            ],
            'sold' => [
                'count' => $soldCount,
                'percentage' => $totalExpected > 0 ? round(($soldCount / $totalExpected) * 100, 2) : 0
            ],
            'not_loaded' => [
                'count' => $notLoadedCount,
                'percentage' => $totalExpected > 0 ? round(($notLoadedCount / $totalExpected) * 100, 2) : 0
            ],
            'financials' => [
                'total_revenue' => $totalSoldPrice,
                'total_profit' => $profit,
                'import_costs' => [
                    'total' => (float) $container->costo_importacion_general,
                    'aplicado' => (bool) $container->aplicar_costos
                ]
            ],
            'categories' => [
                'motores' => $items->filter(fn($item) => str_contains(strtolower($item->tipo), 'motor'))->count(),
                'cajas' => $items->filter(fn($item) => str_contains(strtolower($item->tipo), 'caja'))->count(),
                'camaras' => $items->filter(fn($item) => str_contains(strtolower($item->tipo), 'cámara') || str_contains(strtolower($item->tipo), 'camara'))->count(),
                'autopartes' => $items->where('tipo', 'AUTOPARTE')->count(),
            ]
        ];

        // Motor breakdown by marca and modelo
        $motorBreakdown = \App\Models\Inventario::where('container_id', $id)
            ->where('tipo', 'LIKE', '%MOTOR%')
            ->selectRaw("COALESCE(NULLIF(marca, ''), 'SIN MARCA') as marca, COALESCE(NULLIF(modelo, ''), 'SIN MODELO') as modelo, COUNT(*) as cantidad")
            ->groupBy('marca', 'modelo')
            ->orderBy('cantidad', 'desc')
            ->get();

        return inertia('Container/Show', [
            'container' => $container,
            'stats' => $stats,
            'motorBreakdown' => $motorBreakdown
        ]);
    }

    /**
     * Muestra el formulario de edición de un contenedor.
     *
     * @param  \App\Models\Container  $partida  Modelo de contenedor (herencia de ruta).
     * @param  string  $id  Identificador único del contenedor.
     * @return \Inertia\Response
     */
    public function edit(Container $partida, $id)
    {
        $data = Container::findOrFail($id);
        return inertia('Container/Edit', [
            'container' => $data,
        ]);
    }

    /**
     * Actualiza el contenedor en la base de datos y recalcula el prorrateo de costos.
     *
     * @param  \Illuminate\Http\Request  $request  Petición HTTP con los datos modificados.
     * @param  int  $id  Identificador único del contenedor.
     * @return \Illuminate\Http\RedirectResponse
     */
    public function update(Request $request, int $id)
    {
        $validated = $request->validate([
            'cod' => 'required|string|max:255',
            'expediente' => 'nullable|string|max:255',
            'fecha' => 'nullable|date',
            'hora' => 'nullable|string|max:50',
            'motores' => 'nullable|integer|min:0',
            'cajas' => 'nullable|integer|min:0',
            'camaras' => 'nullable|integer|min:0',
            'accesorios' => 'nullable|integer|min:0',
            'costo_importacion_general' => 'nullable|numeric|min:0',
            'tasa_bcv' => 'nullable|numeric|min:0',
            'prorrateo_gastos' => 'nullable|numeric|min:0',
            'porcentaje_utilidad' => 'nullable|numeric|min:0|max:500',
            'aplicar_costos' => 'nullable|boolean',
        ]);

        DB::transaction(function () use ($validated, $id) {
            $container = Container::lockForUpdate()->findOrFail($id);
            $container->fill($validated);
            $container->save();

            // Propagar solo a los ítems pertenecientes a este contenedor (sin reasignar otros por expediente)
            $items = \App\Models\Inventario::with('maintenances.items')
                ->where('container_id', $container->id)
                ->get();

            $this->propagateCostsToItems($container, $items);
        });

        return redirect()->route('container')->with('success', 'Contenedor y costos actualizados correctamente');
    }

    /**
     * Propaga costos del contenedor a sus ítems asociados sin alterar precios de ítems ya VENDIDOS.
     */
    private function propagateCostsToItems(Container $container, $items): void
    {
        if ($items->isEmpty()) {
            return;
        }

        $rate = ($container->tasa_bcv !== null && (float) $container->tasa_bcv > 0) ? (float) $container->tasa_bcv : null;
        $prorrateo = $container->prorrateo_gastos !== null ? (float) $container->prorrateo_gastos : null;
        $utilidad = $container->porcentaje_utilidad !== null ? (float) $container->porcentaje_utilidad : null;

        foreach ($items as $item) {
            // Proteger precios históricos de artículos ya vendidos
            if ($item->status === 'VENDIDO') {
                continue;
            }

            $updateData = [
                'container_id' => $container->id,
            ];
            if ($container->expediente) {
                $updateData['expediente'] = $container->expediente;
            }

            $isCamara = $item->is_camara;
            $isCaja = $item->is_caja;
            if ($prorrateo !== null && !$isCamara && !$isCaja) {
                $updateData['prorrateo_gastos'] = $prorrateo;
            }

            if ($utilidad !== null) {
                $updateData['porcentaje_utilidad'] = $utilidad;
            }

            if ($container->fecha) {
                $updateData['fecha_tasa_bcv'] = $container->fecha;
            }

            if ($rate && $rate > 0) {
                $updateData['tasa_bcv'] = $rate;
            }

            $itemProrrateo = array_key_exists('prorrateo_gastos', $updateData)
                ? (float) $updateData['prorrateo_gastos']
                : (float) ($item->prorrateo_gastos ?? 0);
            $itemUtilidad = array_key_exists('porcentaje_utilidad', $updateData)
                ? (float) $updateData['porcentaje_utilidad']
                : (float) ($item->porcentaje_utilidad ?? 20);
            $costoBs = (float) ($item->costo_importacion_unitario ?? 0);
            $costoUsd = (float) ($item->costo ?? 0);

            if ($rate && $rate > 0) {
                if ($costoBs > 0) {
                    $costoUsd = round($costoBs / $rate, 2);
                    $updateData['costo'] = $costoUsd;
                } elseif ($costoUsd > 0) {
                    $costoBs = round($costoUsd * $rate, 2);
                    $updateData['costo_importacion_unitario'] = $costoBs;
                }
            }

            if ($costoBs > 0) {
                $costoTaller = (float) $item->costo_taller;
                $landedBs = $costoBs + $itemProrrateo + $costoTaller;
                $baseImponibleBs = round($landedBs * (1 + ($itemUtilidad / 100)), 2);
                $updateData['price'] = $baseImponibleBs;

                if ($rate && $rate > 0) {
                    $precioConIvaBs = $baseImponibleBs * 1.16;
                    $updateData['price_sale'] = round($precioConIvaBs / $rate, 2);
                }
            }

            if (!empty($updateData)) {
                \App\Models\Inventario::where('id', $item->id)->update($updateData);
            }
        }
    }



    /**
     * Elimina el contenedor de la base de datos.
     *
     * @param  \Illuminate\Http\Request  $request  Petición HTTP.
     * @param  int  $id  Identificador único del contenedor a eliminar.
     * @return \Illuminate\Http\RedirectResponse
     */
    public function destroy(Request $request, int $id)
    {
        $container = Container::findOrFail($id);
        $container->delete();
        return redirect()->route('container');
    }
}
