<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Billing;
use App\Models\Inventario;
use App\Models\Bitacora;
use App\Models\ReverseBill;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use GuzzleHttp\Client;
use Symfony\Component\DomCrawler\Crawler;
use App\Models\ExchangeRate;
use App\Models\BillingRequest;
use App\Models\Maintenance;
use Carbon\Carbon;

/**
 * Controlador para la facturación, registro de ventas y devoluciones.
 * 
 * Este controlador administra el ciclo comercial: creación y edición de facturas,
 * obtención automática de la tasa oficial de cambio del Banco Central de Venezuela (BCV),
 * procesamiento de devoluciones (totales, por garantía o desincorporación),
 * registro de auditoría en Bitácora y generación de facturas en PDF.
 */
class BillingsController extends Controller
{
    /**
     * Crea un registro de auditoría en la Bitácora de cambios para facturación.
     *
     * @param  string  $action  Acción realizada (UPDATE, DELETE, REVERSE, etc.).
     * @param  string|int  $billingId  Identificador o número de la factura.
     * @param  string  $field  Campo modificado en caso de actualización.
     * @param  string  $oldValue  Valor anterior.
     * @param  string  $newValue  Valor nuevo asignado.
     * @return void
     */
    private function createBitacoraEntry($action, $billingId, $field = '', $oldValue = '', $newValue = '')
    {
        if ($action == 'UPDATE') {
            $action = 'UPDATE';
            $descrip = "Factura: $billingId, $field: $oldValue, $newValue";
        } else if ($action == 'DELETE') {
            $action = 'DELETE';
            $descrip = "Factura: $billingId";
        } else if ($action == 'REVERSE') {
            $action = 'REVERSE';
            $descrip = "Factura: $billingId";
        }
        Bitacora::create([
            'users_id' => Auth::user()->id,
            'action' => $action,
            'description' => $descrip,
        ]);
    }
    /**
     * Muestra el listado completo de facturas registradas en orden descendente.
     *
     * @return \Inertia\Response
     */
    public function index()
    {
        $billings = Billing::with(['partida.container', 'inventario.container', 'secondPartida.container', 'secondInventario.container', 'billingRequests'])
            ->orderBy('id', 'desc')
            ->get();
        return inertia('Bill/Index', [
            'Facturas' => $billings
        ]);
    }

    /**
     * Muestra el formulario de creación de factura para un artículo específico del inventario.
     * 
     * Resuelve los datos de cotización (tasa de cambio oficial del BCV) consultándolos
     * en tiempo real mediante Guzzle e integrando datos previos si provienen de una solicitud de facturación.
     *
     * @param  \Illuminate\Http\Request  $request  Petición con identificadores opcionales de solicitud.
     * @param  string|int  $id  Identificador único del artículo a facturar.
     * @return \Inertia\Response|\Illuminate\Http\RedirectResponse
     */
    public function create(Request $request, $id)
    {
        $user = auth()->user();
        if ($user->hasAnyRole(['MECANICO', 'Tecnico', 'Mecanico', 'TECNICO']) && !$user->hasAnyRole(['Superusuario', 'Administrador', 'SUPERUSUARIO', 'ADMINISTRADOR'])) {
            return app(\App\Http\Controllers\ScanController::class)->directToMaintenance($id);
        }

        $requestId = $request->input('request_id');
        $billing = Inventario::with('container')->findOrFail($id);

        // Evitar abrir el formulario de nueva venta si el artículo ya fue vendido o facturado
        $alreadyBilled = Billing::where(function ($q) use ($billing) {
                $q->where('partida_id', $billing->id)
                  ->orWhere('second_partida_id', $billing->id);
            })
            ->where(function ($q) {
                $q->whereNull('status')->orWhere('status', '!=', 'ANULADA');
            })
            ->exists();

        if ($billing->status === 'VENDIDO' || $alreadyBilled) {
            return redirect()->route('billing')
                ->with('error', 'Este artículo ya fue vendido o facturado anteriormente. No se puede registrar una venta duplicada.');
        }

        $requestTasa = null;
        $requestedPriceUsd = null;
        if ($requestId) {
            $billingRequest = BillingRequest::find($requestId);
            if ($billingRequest) {
                $requestedPriceUsd = (float) $billingRequest->price;
                $billing->price_sale = (string) $billingRequest->price;
                $billing->client_name = $billingRequest->client_name;
                $billing->client_cedula = $billingRequest->client_cedula;
                $billing->client_phone = $billingRequest->client_phone;
                $billing->client_address = $billingRequest->client_address;
                if (!empty($billingRequest->observation)) {
                    if (!empty($billing->observation) && strpos($billing->observation, $billingRequest->observation) === false) {
                        $billing->observation = $billing->observation . ' | ' . $billingRequest->observation;
                    } else {
                        $billing->observation = $billingRequest->observation;
                    }
                }
                $billing->billing_request_id = $requestId;
                $billing->client_cedula_url = $billingRequest->client_cedula_file ? asset('storage/' . $billingRequest->client_cedula_file) : null;
                if ($billingRequest->tasa_bcv && (float) $billingRequest->tasa_bcv > 0) {
                    $requestTasa = (float) $billingRequest->tasa_bcv;
                }
            }

            // Remove the notification for the current user who is taking the request
            $user->notifications()
                ->where('data->billing_request_id', $requestId)
                ->delete();
        }

        $billing->serial_image_url = $billing->serial_image_path ? asset('storage/' . $billing->serial_image_path) : null;

        $latestRate = app(\App\Services\BcvRateService::class)->getLatestRate();
        $billing->loadMissing(['container', 'maintenances.items']);
        $pricingService = app(\App\Services\PricingService::class);
        $registeredRate = $pricingService->resolveRate($billing, $latestRate);
        $tasa = ($requestTasa && $requestTasa > 0) ? $requestTasa : $registeredRate;
        $costoDeclarado = $pricingService->calculateDeclaredUsdForBilling($billing, $tasa);

        return inertia('Bill/Create', [
            'data' => $billing,
            'tasa_bcv' => $tasa,
            'costo_declarado' => $costoDeclarado,
        ]);
    }

    /**
     * Almacena una nueva factura recién creada en la base de datos.
     * 
     * Limpia formatos numéricos locales, asocia el usuario que registra la venta,
     * actualiza el estado del artículo en inventario a 'VENDIDO', registra el precio real de venta
     * y marca como procesada la solicitud de facturación asociada si existiera.
     *
     * @param  \Illuminate\Http\Request  $request  Petición HTTP con los datos de facturación.
     * @return \Illuminate\Http\RedirectResponse
     */
    public function store(Request $request)
    {
        $request->validate([
            'partida_id' => 'required|integer|exists:inventarios,id',
            'numero_factura' => 'required_without:numero_control|nullable|string|max:100',
            'numero_control' => 'required_without:numero_factura|nullable|string|max:100',
            'client_name' => 'required|string|max:255',
            'warranty_months' => 'nullable|integer|min:' . Billing::MIN_WARRANTY_MONTHS . '|max:' . Billing::MAX_WARRANTY_MONTHS,
        ], [
            'numero_factura.required_without' => 'Debe ingresar el número de factura o el número de control antes de procesar.',
            'numero_control.required_without' => 'Debe ingresar el número de factura o el número de control antes de procesar.',
            'client_name.required' => 'Debe ingresar el nombre del cliente antes de procesar.',
            'warranty_months.min' => 'La vigencia mínima de la póliza de garantía es de 1 mes.',
            'warranty_months.max' => 'La vigencia máxima de la póliza de garantía no puede exceder los 4 meses.',
        ]);

        $idempotencyKey = trim((string) $request->input('idempotency_key', ''));
        if ($idempotencyKey !== '' && Cache::has('billing_store_done:' . $idempotencyKey)) {
            return redirect()->route('billing')
                ->with('error', 'Esta venta ya fue registrada anteriormente. No se creó un registro duplicado.');
        }

        $idemLock = $idempotencyKey !== '' ? Cache::lock('billing_store_lock:' . $idempotencyKey, 15) : null;
        if ($idemLock && !$idemLock->get()) {
            return redirect()->route('billing')
                ->with('error', 'Esta factura ya se está procesando en este momento. Espera unos segundos y verifica el listado.');
        }

        $valorD = $request->input('divisa');

        // Helper function to clean numeric input (unificado con CurrencyParser)
        $cleanNumeric = function ($value) {
            return \App\Support\CurrencyParser::toFloat($value);
        };

        try {
        $txResult = DB::transaction(function () use ($request, $valorD, $cleanNumeric) {
            // Verificar que el número de factura no esté duplicado en otra factura ACTIVA
            $numeroFacturaClean = trim((string) $request->input('numero_factura', ''));
            if ($numeroFacturaClean !== '') {
                $duplicateInvoiceNumber = Billing::active()
                    ->where('numero_factura', $numeroFacturaClean)
                    ->lockForUpdate()
                    ->exists();
                if ($duplicateInvoiceNumber) {
                    return [
                        'duplicate' => true,
                        'message' => "Ya existe una factura activa con el número #{$numeroFacturaClean}. No se creó un duplicado.",
                    ];
                }
            }

            // Bloquear fila de inventario para evitar ventas duplicadas por múltiples clics o reintentos de red
            $inventario = Inventario::where('id', $request->partida_id)->lockForUpdate()->firstOrFail();

            $hasActiveBilling = Billing::where(function ($q) use ($inventario) {
                    $q->where('partida_id', $inventario->id)
                      ->orWhere('second_partida_id', $inventario->id);
                })
                ->where(function ($q) {
                    $q->whereNull('status')->orWhere('status', '!=', 'ANULADA');
                })
                ->exists();

            if ($inventario->status === 'VENDIDO' || $hasActiveBilling) {
                return [
                    'duplicate' => true,
                    'message' => 'Esta venta ya fue registrada anteriormente. Se evitó crear un registro duplicado.',
                ];
            }

            if (in_array($inventario->status, ['INOPERATIVO-DESARMADO', 'USO INTERNO'], true)) {
                return [
                    'duplicate' => true,
                    'message' => "El artículo no está disponible para la venta (Estatus: {$inventario->status}).",
                ];
            }

            $requestId = $request->input('billing_request_id');
            $billingRequest = null;
            $secondInv = null;

            if ($requestId) {
                $billingRequest = \App\Models\BillingRequest::where('id', $requestId)->lockForUpdate()->first();
                if ($billingRequest && $billingRequest->status === 'processed') {
                    return [
                        'duplicate' => true,
                        'message' => 'Esta solicitud de facturación ya fue procesada anteriormente. Se evitó un registro duplicado.',
                    ];
                }
                if ($billingRequest && $billingRequest->second_partida_id) {
                    $secondInv = Inventario::where('id', $billingRequest->second_partida_id)->lockForUpdate()->first();
                    if ($secondInv) {
                        $secondHasActiveBilling = Billing::where(function ($q) use ($secondInv) {
                                $q->where('partida_id', $secondInv->id)
                                  ->orWhere('second_partida_id', $secondInv->id);
                            })
                            ->where(function ($q) {
                                $q->whereNull('status')->orWhere('status', '!=', 'ANULADA');
                            })
                            ->exists();

                        if ($secondInv->status === 'VENDIDO' || $secondHasActiveBilling) {
                            return [
                                'duplicate' => true,
                                'message' => 'La segunda cámara vinculada ya fue vendida anteriormente. Se evitó un registro duplicado.',
                            ];
                        }
                    }
                }
            }

            $partida = new Billing();
            $excludeOnStore = ['idempotency_key'];
            if (!Billing::hasWarrantyMonthsColumn()) {
                $excludeOnStore[] = 'warranty_months';
            }
            $partida->fill($request->except($excludeOnStore));
            if (Billing::hasWarrantyMonthsColumn() && $request->filled('warranty_months')) {
                $partida->warranty_months = Billing::clampWarrantyMonths((int) $request->input('warranty_months'));
            }

            $numericDivisa = $cleanNumeric($valorD);
            $partida->divisa = $numericDivisa;

            // Use the full sale price for the dashboard total
            $salePrice = $cleanNumeric($request->input('priceDivisa'));
            $partida->total = $salePrice > 0 ? $salePrice : $numericDivisa;

            $partida->user_id = Auth::id(); // Assign current user
            if (empty($partida->status)) {
                $partida->status = 'ACTIVA';
            }
            $partida->save();

            // 1. Update Inventario Status and Record the actual sale price
            $inventario->update([
                'status' => 'VENDIDO',
                'price_sale' => $partida->total
            ]);

            // 2. Handle Billing Request
            if ($requestId) {
                if ($billingRequest) {
                    $billingRequest->update(['status' => 'processed']);
                    if ($billingRequest->second_partida_id) {
                        $partida->second_partida_id = $billingRequest->second_partida_id;
                        if (empty($partida->observaciones) && !empty($billingRequest->observation)) {
                            $partida->observaciones = $billingRequest->observation;
                        }
                        $partida->save();

                        if ($secondInv && $secondInv->status !== 'VENDIDO') {
                            $secondInv->update(['status' => 'VENDIDO', 'price_sale' => 0]);
                        }
                    }
                }
                // Delete notifications for ALL users since the sale is finished!
                DB::table('notifications')
                    ->where(function ($query) use ($requestId) {
                        $query->where('data->billing_request_id', $requestId)
                              ->orWhere('data', 'like', '%"billing_request_id":' . $requestId . '%');
                    })
                    ->delete();
            }

            // Also clean up any pending requests for this motor/partida
            $pendingRequests = \App\Models\BillingRequest::where('partida_id', $inventario->id)
                ->where('status', 'pending')
                ->get();

            foreach ($pendingRequests as $pReq) {
                $pReq->update(['status' => 'processed']);
                DB::table('notifications')
                    ->where(function ($query) use ($pReq) {
                        $query->where('data->billing_request_id', $pReq->id)
                              ->orWhere('data', 'like', '%"billing_request_id":' . $pReq->id . '%');
                    })
                    ->delete();
            }

            return [
                'duplicate' => false,
                'partida' => $partida,
                'inventario' => $inventario,
            ];
        });

        } finally {
            if ($idemLock) {
                $idemLock->release();
            }
        }

        if (!empty($txResult['duplicate'])) {
            return redirect()->route('billing')->with('error', $txResult['message']);
        }

        if ($idempotencyKey !== '') {
            Cache::put('billing_store_done:' . $idempotencyKey, true, now()->addMinutes(10));
        }

        $partida = $txResult['partida'];
        $inventario = $txResult['inventario'];

        // Run full cleanup
        \App\Models\BillingRequest::cleanupNotifications();

        // Notify via Telegram Group (outside DB transaction so network latency never locks tables)
        $itemName = $inventario ? "{$inventario->marca} {$inventario->modelo}" : 'Ítem';
        $docLabel = $partida->numero_factura
            ? "📄 <b>Factura:</b> #{$partida->numero_factura}"
            : "📄 <b>Control:</b> #{$partida->numero_control}";
        $telegramMessage = "✅ <b>Factura Registrada</b>\n\n"
            . "{$docLabel}\n"
            . "📦 <b>Artículo:</b> {$itemName}\n"
            . "👤 <b>Cliente:</b> {$partida->client_name}\n"
            . "💵 <b>Monto:</b> $" . number_format($partida->total, 2) . "\n"
            . "👤 <b>Registrada por:</b> " . Auth::user()->name;
        \App\Services\TelegramService::sendMessage($telegramMessage);

        $redirect = redirect()->route('billing')->with('success', 'Factura registrada con éxito.')->with('billing_ids', [$partida->id]);

        // Solo los motores generan póliza de garantía automáticamente al facturar;
        // las cajas y cámaras se emiten únicamente desde Historial de Ventas (/billing).
        $tipo = strtoupper($partida->tipo_item ?? ($inventario->tipo ?? ''));
        if (str_contains($tipo, 'MOTOR')) {
            $redirect = $redirect->with('warranty_ids', [$partida->id]);
        }

        return $redirect;
    }

    /**
     * Muestra los detalles de una factura específica (Inactivo, redirigido a show de inventario).
     *
     * @param  string  $id  Identificador único de la factura.
     * @return void
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Muestra el formulario para editar los datos de facturación de una factura existente.
     *
     * @param  \App\Models\Billing  $bill  Instancia de la factura inyectada por Implicit Model Binding.
     * @return \Inertia\Response
     */
    public function edit(Billing $bill)
    {
        $bill->load(['inventario.container', 'secondInventario.container']);

        $availableItems = Inventario::where('status', 'DISPONIBLE')
            ->withoutActiveBilling()
            ->select('id', 'codInv', 'tipo', 'marca', 'modelo', 'serial', 'año', 'price', 'container_id', 'observation')
            ->with('container:id,cod,expediente')
            ->orderBy('id', 'desc')
            ->get();

        return inertia('Bill/Edit', [
            'bill' => $bill,
            'availableItems' => $availableItems,
        ]);
    }

    /**
     * Actualiza una factura específica y registra las modificaciones en la Bitácora.
     *
     * @param  \Illuminate\Http\Request  $request  Petición HTTP con los datos modificados.
     * @param  int  $id  Identificador único de la factura.
     * @return \Illuminate\Http\RedirectResponse
     */
    public function update(Request $request, int $id)
    {
        $request->validate([
            'warranty_months' => 'nullable|integer|min:' . Billing::MIN_WARRANTY_MONTHS . '|max:' . Billing::MAX_WARRANTY_MONTHS,
        ], [
            'warranty_months.min' => 'La vigencia mínima de la póliza de garantía es de 1 mes.',
            'warranty_months.max' => 'La vigencia máxima de la póliza de garantía no puede exceder los 4 meses.',
        ]);

        $errorResponse = DB::transaction(function () use ($request, $id) {
            $billing = Billing::with(['inventario', 'secondInventario'])->lockForUpdate()->findOrFail($id);

            // --- Verificación y cambio de Ítem (partida_id) ---
            $newPartidaId = $request->input('partida_id');
            $oldPartidaId = $billing->partida_id;

            if (!empty($newPartidaId) && (int) $newPartidaId !== (int) $oldPartidaId) {
                $newItem = Inventario::lockForUpdate()->find($newPartidaId);
                if (!$newItem) {
                    return ['partida_id' => 'El nuevo elemento de inventario seleccionado no existe.'];
                }

                // Validar que el nuevo ítem esté DISPONIBLE y no tenga otra factura ACTIVA
                $isSoldOnOtherBill = Billing::active()
                    ->where('id', '!=', $billing->id)
                    ->where(function ($q) use ($newItem) {
                        $q->where('partida_id', $newItem->id)
                          ->orWhere('second_partida_id', $newItem->id);
                    })
                    ->exists();
                if ($newItem->status !== 'DISPONIBLE' || $isSoldOnOtherBill) {
                    $cod = $newItem->codInv ?: $newItem->id;
                    return [
                        'partida_id' => "El ítem #{$newItem->id} (Nro. Inv: {$cod} - {$newItem->marca} {$newItem->modelo}) no está DISPONIBLE o ya fue vendido. (Estatus actual: {$newItem->status})"
                    ];
                }

                // Liberar ítem anterior a DISPONIBLE
                $oldItem = $billing->inventario;
                if ($oldItem) {
                    $oldItem->update([
                        'status' => 'DISPONIBLE',
                        'price_sale' => null,
                    ]);

                    $oldCod = $oldItem->codInv ?: $oldItem->id;
                    $newCod = $newItem->codInv ?: $newItem->id;

                    $this->createBitacoraEntry(
                        'UPDATE',
                        $billing->numero_factura,
                        'partida_id',
                        "Ítem anterior liberado a DISPONIBLE: #{$oldItem->id} [Nro. Inv: {$oldCod}] {$oldItem->marca} {$oldItem->modelo}",
                        "Nuevo ítem asignado como VENDIDO: #{$newItem->id} [Nro. Inv: {$newCod}] {$newItem->marca} {$newItem->modelo}"
                    );
                }

                // Asignar y marcar nuevo ítem como VENDIDO
                $newItem->update([
                    'status' => 'VENDIDO',
                    'price_sale' => $billing->total ?? $billing->divisa ?? $newItem->price_sale,
                ]);

                // Sincronizar también la solicitud de facturación asociada si existía
                \App\Models\BillingRequest::where('partida_id', $oldPartidaId)
                    ->where(function ($q) use ($billing) {
                        if (!empty($billing->client_cedula)) {
                            $q->where('client_cedula', $billing->client_cedula);
                        } elseif (!empty($billing->client_name)) {
                            $q->where('client_name', $billing->client_name);
                        }
                    })
                    ->update(['partida_id' => $newItem->id]);

                $billing->partida_id = $newItem->id;
            }

            // --- Manejo de second_partida_id (por si es juego de cámaras) ---
            if ($request->has('second_partida_id')) {
                $newSecondId = $request->input('second_partida_id');
                $oldSecondId = $billing->second_partida_id;

                if ((int) $newSecondId !== (int) $oldSecondId) {
                    if (!empty($newSecondId)) {
                        $newSecondItem = Inventario::lockForUpdate()->find($newSecondId);
                        if (!$newSecondItem) {
                            return ['second_partida_id' => 'La segunda cámara seleccionada no existe.'];
                        }
                        $isSecondSold = Billing::active()
                            ->where('id', '!=', $billing->id)
                            ->where(function ($q) use ($newSecondItem) {
                                $q->where('partida_id', $newSecondItem->id)
                                  ->orWhere('second_partida_id', $newSecondItem->id);
                            })
                            ->exists();
                        if ($newSecondItem->status !== 'DISPONIBLE' || $isSecondSold) {
                            return ['second_partida_id' => "La segunda cámara #{$newSecondItem->id} no está DISPONIBLE o ya fue vendida."];
                        }

                        $oldSecond = $billing->secondInventario;
                        if ($oldSecond) {
                            $oldSecond->update(['status' => 'DISPONIBLE', 'price_sale' => null]);
                        }

                        $newSecondItem->update(['status' => 'VENDIDO', 'price_sale' => 0]);
                        $billing->second_partida_id = $newSecondItem->id;
                    } else {
                        $oldSecond = $billing->secondInventario;
                        if ($oldSecond) {
                            $oldSecond->update(['status' => 'DISPONIBLE', 'price_sale' => null]);
                        }
                        $billing->second_partida_id = null;
                    }
                }
            }

            $originalValues = $billing->getOriginal();
            $excludeOnUpdate = ['partida_id', 'second_partida_id'];
            if (!Billing::hasWarrantyMonthsColumn()) {
                $excludeOnUpdate[] = 'warranty_months';
            }
            $campos = $request->except($excludeOnUpdate);
            if (array_key_exists('warranty_months', $campos)) {
                $campos['warranty_months'] = ($campos['warranty_months'] !== null && $campos['warranty_months'] !== '')
                    ? Billing::clampWarrantyMonths((int) $campos['warranty_months'])
                    : null;
            }
            $coleccionA = collect($originalValues);
            $coleccionB = collect($campos);
            $indicesComunes = $coleccionA->intersectByKeys($coleccionB)->keys();
            foreach ($indicesComunes as $indice => $value) {
                $original = $coleccionA[$value];
                $campoVal = $coleccionB[$value];
                if ($original != $campoVal) {
                    $this->createBitacoraEntry('UPDATE', $billing->numero_factura, $indicesComunes[$indice], 'Valor Original: ' . $original, 'Valor Nuevo: ' . $campoVal);
                }
            }

            $billing->fill($campos);
            $billing->save();

            return null;
        });

        if ($errorResponse !== null) {
            return back()->withErrors($errorResponse);
        }

        return redirect()->route('billing');
    }

    /**
     * Elimina una factura específica de la base de datos y audita la acción.
     *
     * @param  \Illuminate\Http\Request  $request  Petición HTTP.
     * @param  int  $id  Identificador único de la factura a eliminar.
     * @return \Illuminate\Http\RedirectResponse
     */
    public function destroy(Request $request, int $id)
    {
        DB::transaction(function () use ($id) {
            $billing = Billing::with(['partida', 'secondPartida'])->lockForUpdate()->findOrFail($id);
            $marca = $billing->partida?->marca ?? 'N/A';
            $modelo = $billing->partida?->modelo ?? '';
            $numeroFactura = $billing->numero_factura ?? ('ID #' . $billing->id);
            $partidaIds = array_filter([$billing->partida_id, $billing->second_partida_id]);

            $billing->delete();

            foreach ($partidaIds as $partidaId) {
                $hasOtherActiveBilling = Billing::where(function ($q) use ($partidaId) {
                        $q->where('partida_id', $partidaId)
                          ->orWhere('second_partida_id', $partidaId);
                    })
                    ->where(function ($q) {
                        $q->whereNull('status')->orWhere('status', '!=', 'ANULADA');
                    })
                    ->exists();

                if (!$hasOtherActiveBilling) {
                    Inventario::where('id', $partidaId)->update(['status' => 'DISPONIBLE']);
                }
            }

            $this->createBitacoraEntry('DELETE', trim($numeroFactura . ' ' . $marca . ' ' . $modelo));
        });

        return redirect()->route('billing');
    }

    /**
     * Muestra el formulario para procesar una devolución o nota de crédito sobre una factura.
     *
     * @param  \App\Models\Billing  $partida  Instancia de la factura (herencia de ruta).
     * @param  string|int  $id  Identificador único de la factura.
     * @return \Inertia\Response
     */
    public function return(Billing $partida, $id)
    {
        $data = Billing::with(['partida.container'])->findOrFail($id);

        $availableItems = Inventario::where('status', 'DISPONIBLE')
            ->where('id', '!=', $data->partida_id)
            ->select('id', 'codInv', 'tipo', 'marca', 'modelo', 'serial', 'año', 'price')
            ->orderBy('id', 'desc')
            ->get();

        return inertia('Bill/Return', [
            'bill' => $data,
            'availableItems' => $availableItems,
        ]);
    }

    /**
     * Consulta y valida el estatus de un ítem de inventario por su ID para operaciones de cambio.
     *
     * @param  int  $id  Identificador único del ítem en inventario.
     * @return \Illuminate\Http\JsonResponse
     */
    public function checkItem($id)
    {
        $idClean = trim((string) $id);
        $item = Inventario::with('container')
            ->where('id', $idClean)
            ->orWhere('codInv', $idClean)
            ->orWhere('codInv', ltrim($idClean, '0'))
            ->orWhere('codInv', str_pad($idClean, 4, '0', STR_PAD_LEFT))
            ->first();

        if (!$item) {
            return response()->json([
                'success' => false,
                'message' => 'No se encontró ningún elemento con el código o ID especificado (' . $id . ').',
            ], 404);
        }

        $excludeBillId = request()->query('exclude_bill_id');
        $hasOtherBill = Billing::active()
            ->where(function ($q) use ($item) {
                $q->where('partida_id', $item->id)
                  ->orWhere('second_partida_id', $item->id);
            })
            ->when($excludeBillId, function ($q) use ($excludeBillId) {
                $q->where('id', '!=', $excludeBillId);
            })
            ->exists();

        $isSold = $item->status === 'VENDIDO' || $hasOtherBill;
        $isAvailable = $item->status === 'DISPONIBLE' && !$hasOtherBill;

        return response()->json([
            'success' => true,
            'item' => [
                'id' => $item->id,
                'codInv' => $item->codInv,
                'formatted_cod' => $item->formatted_cod,
                'tipo' => $item->tipo,
                'marca' => $item->marca,
                'modelo' => $item->modelo,
                'serial' => $item->serial,
                'año' => $item->año,
                'status' => $item->status,
                'price' => $item->price,
                'is_camara' => $item->is_camara,
                'camera_side' => $item->camera_side,
                'camera_side_label' => $item->camera_side_label,
                'observation' => $item->observation,
                'expediente' => $item->expediente ?? ($item->container ? $item->container->expediente : null),
                'container_cod' => $item->container ? $item->container->cod : null,
                'is_available' => $isAvailable,
                'is_sold' => $isSold,
            ],
        ]);
    }

    /**
     * Procesa la solicitud de devolución (Total, Temporal/Garantía, Desincorporación o Cambio de Ítem),
     * actualizando el inventario, generando la nota de crédito (ReverseBill) y auditando la bitácora.
     *
     * @param  \Illuminate\Http\Request  $request  Petición HTTP con los datos de nota de crédito.
     * @param  int  $id  Identificador único de la factura a anular/devolver.
     * @return \Illuminate\Http\RedirectResponse
     */
    public function returnSubmit(Request $request, int $id)
    {
        $returnType = $request->input('return_type', 'TOTAL');

        // Validar tipo de devolución
        if (!in_array($returnType, ['TOTAL', 'TEMPORAL', 'DESINCORPORACION', 'CAMBIO'])) {
            return back()->withErrors(['return_type' => 'Tipo de devolución no válido.']);
        }

        if ($returnType === 'CAMBIO') {
            $request->validate([
                'nuevo_partida_id' => 'required|integer|exists:inventarios,id',
            ], [
                'nuevo_partida_id.required' => 'Debe ingresar o seleccionar el ID del nuevo elemento (motor, caja, cámara, etc.).',
                'nuevo_partida_id.exists' => 'El elemento indicado con ese ID no existe en el inventario.',
            ]);
        }

        $txResult = DB::transaction(function () use ($request, $id, $returnType) {
            $billing = Billing::with(['partida.container', 'secondPartida.container'])->lockForUpdate()->findOrFail($id);

            // Evitar doble devolución/anulación por múltiples clics en hosting lento
            if ($billing->status === 'ANULADA') {
                return ['errors' => ['return_type' => 'Esta factura ya fue anulada/devuelta anteriormente. No se registró un duplicado.']];
            }

            $inventario = $billing->partida_id ? Inventario::lockForUpdate()->find($billing->partida_id) : null;
            $secondInventario = $billing->second_partida_id ? Inventario::lockForUpdate()->find($billing->second_partida_id) : null;

            $newItem = null;
            if ($returnType === 'CAMBIO') {
                $nuevoPartidaId = (int) $request->input('nuevo_partida_id');
                if ($inventario && $nuevoPartidaId === (int) $inventario->id) {
                    return ['errors' => ['nuevo_partida_id' => 'El nuevo elemento no puede ser el mismo elemento actual de la factura.']];
                }

                $newItem = Inventario::lockForUpdate()->findOrFail($nuevoPartidaId);
                $hasActiveBillOnNew = Billing::active()
                    ->where('id', '!=', $billing->id)
                    ->where(function ($q) use ($newItem) {
                        $q->where('partida_id', $newItem->id)
                          ->orWhere('second_partida_id', $newItem->id);
                    })
                    ->exists();
                if ($newItem->status !== 'DISPONIBLE' || $hasActiveBillOnNew) {
                    return ['errors' => ['nuevo_partida_id' => "El elemento #{$newItem->id} ({$newItem->tipo} {$newItem->marca}) no está DISPONIBLE (Estatus actual: {$newItem->status})."]];
                }
            }

            // 1. Determinar nuevo estado para el inventario saliente
            $newStatus = 'DISPONIBLE';
            $actionVerb = 'DEVOLUCIÓN TOTAL';

            if ($returnType === 'TEMPORAL') {
                $newStatus = 'GARANTIA';
                $actionVerb = 'DEVOLUCIÓN POR GARANTÍA';
            } elseif ($returnType === 'DESINCORPORACION') {
                $newStatus = 'DESINCORPORADO';
                $actionVerb = 'DESINCORPORACIÓN';
            } elseif ($returnType === 'CAMBIO') {
                $oldItemDisposition = $request->input('old_item_status', 'GARANTIA');
                $newStatus = in_array($oldItemDisposition, ['DISPONIBLE', 'DESINCORPORADO']) ? $oldItemDisposition : 'GARANTIA';
                $actionVerb = 'CAMBIO DE PRODUCTO';
            }

            // 2. Actualizar Inventario (Ítem actual/saliente y segunda cámara si aplica)
            if ($inventario) {
                $inventario->update(['status' => $newStatus]);

                if ($returnType === 'TEMPORAL' || ($returnType === 'CAMBIO' && $newStatus === 'GARANTIA')) {
                    $maintDesc = $returnType === 'CAMBIO'
                        ? "CAMBIO DE PRODUCTO / GARANTÍA. FACTURA ORIGINAL: #" . ($billing->numero_factura ?? 'S/N') . ". REEMPLAZADO POR NUEVO ÍTEM #{$newItem->id} ({$newItem->tipo} {$newItem->marca} {$newItem->modelo})"
                        : 'DEVOLUCIÓN TEMPORAL POR GARANTÍA. FACTURA ORIGINAL: #' . ($billing->numero_factura ?? 'S/N');

                    \App\Models\Maintenance::create([
                        'fecha' => now()->format('Y-m-d'),
                        'descripcion' => $maintDesc,
                        'tipo' => 'GARANTÍA',
                        'status' => 'EN ESPERA',
                        'partida_id' => $inventario->id,
                        'cedula_mecanico' => 0,
                        'nombre_mecanico' => 'POR',
                        'apellido_mecanico' => 'ASIGNAR',
                        'observaciones' => 'Creado automáticamente tras ' . strtolower($actionVerb) . ' de la factura #' . ($billing->numero_factura ?? 'S/N') . '.',
                    ]);
                }
            }

            // Liberar o transicionar también la segunda cámara en devoluciones no-CAMBIO
            if ($secondInventario && $returnType !== 'CAMBIO') {
                $secondInventario->update(['status' => $newStatus]);
            }

            // 3. Si es CAMBIO, actualizar nuevo elemento entrante a VENDIDO
            if ($returnType === 'CAMBIO' && $newItem) {
                $newItem->update([
                    'status' => 'VENDIDO',
                    'price_sale' => $billing->total ?? $newItem->price_sale,
                ]);
            }

            // 4. Registrar Reverse Bill (Nota de Crédito)
            ReverseBill::create([
                'users_id' => Auth::user()->id,
                'numero_factura' => $request->input('numero_factura') ?? $billing->numero_factura ?? 'S/N',
                'numero_control' => $request->input('numero_control') ?? $billing->numero_control ?? 'S/N',
                'numero_nota_credito' => $request->input('numero_nota_credito') ?? 'S/N',
                'numero_factura_afect' => $request->input('numero_factura_afect') ?? $billing->numero_factura_afect ?? $billing->numero_factura ?? 'S/N',
            ]);

            // 5. Entrada en Bitácora
            if ($returnType === 'CAMBIO') {
                $descLog = mb_strtoupper("{$actionVerb} EN FACTURA: {$billing->numero_factura}. " .
                    "ÍTEM ANTERIOR (#" . ($inventario ? $inventario->id : 'N/A') . "): " . ($inventario ? "{$inventario->tipo} {$inventario->marca} {$inventario->modelo} SERIAL: {$inventario->serial}" : 'N/A') . " (PASÓ A: {$newStatus}) -> " .
                    "NUEVO ÍTEM (#{$newItem->id}): {$newItem->tipo} {$newItem->marca} {$newItem->modelo} SERIAL: {$newItem->serial} (PASÓ A: VENDIDO). " .
                    "NOTA CRÉDITO: " . ($request->input('numero_nota_credito') ?? 'S/N'));
            } else {
                $descLog = mb_strtoupper("{$actionVerb} DE FACTURA: {$billing->numero_factura}. " .
                    "NOTA CRÉDITO: " . ($request->input('numero_nota_credito') ?? 'S/N') . ". " .
                    "ESTADO DE ITEM (#" . ($inventario ? $inventario->id : 'N/A') . "): {$newStatus}");
            }

            Bitacora::create([
                'users_id' => Auth::user()->id,
                'action' => mb_strtoupper($actionVerb),
                'description' => $descLog,
            ]);

            // 6. Actualizar Factura
            if ($returnType === 'CAMBIO') {
                $motivoCambio = $request->input('motivo_cambio') ? " | MOTIVO: " . trim($request->input('motivo_cambio')) : '';
                $obsLog = "CAMBIO DE ARTÍCULO [" . now()->format('d/m/Y H:i') . "]: ÍTEM ANTERIOR #" . ($inventario ? $inventario->id . " ({$inventario->tipo} {$inventario->marca} {$inventario->modelo} SERIAL: {$inventario->serial})" : 'N/A') .
                    " REEMPLAZADO POR NUEVO ÍTEM #{$newItem->id} ({$newItem->tipo} {$newItem->marca} {$newItem->modelo} SERIAL: {$newItem->serial}). NC: " . ($request->input('numero_nota_credito') ?? 'S/N') . $motivoCambio;

                $billing->update([
                    'fecha' => $request->input('fecha_cambio') ?? now()->format('Y-m-d'),
                    'hora' => now()->format('H:i:s'),
                    'partida_id' => $newItem->id,
                    'numero_nota_credito' => $request->input('numero_nota_credito') ?? $billing->numero_nota_credito,
                    'numero_factura_afect' => $request->input('numero_factura_afect') ?? $billing->numero_factura_afect ?? $billing->numero_factura,
                    'observaciones' => trim(($billing->observaciones ? $billing->observaciones . " \n---\n " : "") . $obsLog),
                ]);
            } elseif ($returnType !== 'TEMPORAL') {
                $billing->update(['status' => 'ANULADA']);
            }

            return [
                'billing' => $billing,
                'inventario' => $inventario,
                'newItem' => $newItem,
                'newStatus' => $newStatus,
                'actionVerb' => $actionVerb,
            ];
        });

        if (!empty($txResult['errors'])) {
            $firstMsg = is_array($txResult['errors']) ? reset($txResult['errors']) : 'Error al procesar devolución.';
            return back()->withErrors($txResult['errors'])->with('error', $firstMsg);
        }

        $billing = $txResult['billing'];
        $inventario = $txResult['inventario'];
        $newItem = $txResult['newItem'];
        $newStatus = $txResult['newStatus'];
        $actionVerb = $txResult['actionVerb'];

        // 7. Notificación vía Telegram
        if ($returnType === 'CAMBIO') {
            $oldName = $inventario ? "{$inventario->tipo} {$inventario->marca} {$inventario->modelo} (ID: #{$inventario->id}, Serial: {$inventario->serial})" : 'Ítem Anterior';
            $newName = "{$newItem->tipo} {$newItem->marca} {$newItem->modelo} (ID: #{$newItem->id}, Serial: {$newItem->serial})";
            $notaCredito = $request->input('numero_nota_credito') ?? 'S/N';
            $telegramMessage = "🔄 <b>Cambio de Ítem en Factura</b>

"
                . "📄 <b>Factura:</b> #{$billing->numero_factura}
"
                . "🧾 <b>Nota de Crédito:</b> #" . ($request->input('numero_nota_credito') ?? 'S/N') . "
"
                . "🔴 <b>Ítem Saliente:</b> {$oldName}
"
                . "🟢 <b>Nuevo Ítem Asignado:</b> {$newName}
"
                . "📦 <b>Estatus Ítem Saliente:</b> {$newStatus}
"
                . "👤 <b>Procesado por:</b> " . Auth::user()->name;
        } else {
            $itemName = $inventario ? "{$inventario->marca} {$inventario->modelo}" : 'Ítem';
            $notaCredito = $request->input('numero_nota_credito') ?? 'S/N';
            $telegramMessage = "⚠️ <b>Registro de Devolución</b>

"
                . "⚙️ <b>Tipo:</b> {$actionVerb}
"
                . "📄 <b>Factura Afectada:</b> #{$billing->numero_factura}
"
                . "🧾 <b>Nota de Crédito:</b> #{$notaCredito}
"
                . "📦 <b>Motor/Ítem:</b> {$itemName}
"
                . "👤 <b>Procesado por:</b> " . Auth::user()->name;
        }
        \App\Services\TelegramService::sendMessage($telegramMessage);

        return redirect()->route('billing')->with('success', "{$actionVerb} procesada con éxito.");
    }


    /**
     * Genera y transmite el PDF de la factura utilizando DomPDF.
     *
     * @param  string|int  $id  Identificador único de la factura.
     * @return \Illuminate\Http\Response
     */
    public function pdf($id)
    {
        $bill = Billing::with(['partida.container', 'secondPartida.container'])->findOrFail($id);

        $pdf = \PDF::loadView('reports.invoice', compact('bill'));

        // Define paper size and orientation (optional, already set in view or config)
        $pdf->setPaper('letter', 'portrait');

        return $pdf->stream('Factura-' . str_pad($bill->id, 6, '0', STR_PAD_LEFT) . '.pdf');
    }

    /**
     * Actualiza la duración (en meses, de 1 a 4) de la póliza de garantía de una factura
     * de motor, caja o cámara y registra el cambio en la Bitácora.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\JsonResponse|\Illuminate\Http\RedirectResponse
     */
    public function updateWarranty(Request $request, int $id)
    {
        $validated = $request->validate([
            'warranty_months' => 'required|integer|min:' . Billing::MIN_WARRANTY_MONTHS . '|max:' . Billing::MAX_WARRANTY_MONTHS,
            'start_mode' => 'nullable|in:original,today,saved',
            'warranty_start_date' => 'nullable|date_format:Y-m-d',
        ], [
            'warranty_months.required' => 'Debe seleccionar la vigencia de la póliza de garantía.',
            'warranty_months.integer' => 'La vigencia de la póliza debe ser un número entero de meses.',
            'warranty_months.min' => 'La vigencia mínima de la póliza de garantía es de 1 mes.',
            'warranty_months.max' => 'La vigencia máxima de la póliza de garantía no puede exceder los 4 meses.',
            'start_mode.in' => 'La opción de fecha de inicio seleccionada no es válida.',
            'warranty_start_date.date_format' => 'La fecha de inicio de la garantía debe tener el formato YYYY-MM-DD.',
        ]);

        $bill = Billing::with(['partida', 'secondPartida', 'billingRequests'])->findOrFail($id);
        $warrantyCategory = $bill->resolveWarrantyCategory();

        if (!$warrantyCategory) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'La póliza de garantía solo aplica para motores, cajas y cámaras.',
                ], 422);
            }
            return redirect()->back()->with('error', 'La póliza de garantía solo aplica para motores, cajas y cámaras.');
        }

        $months = Billing::clampWarrantyMonths((int) $validated['warranty_months']);
        $persisted = false;
        $hasChanges = false;
        $startMode = $validated['start_mode'] ?? null;

        $effectiveStartDate = !empty($bill->warranty_start_date) ? (string) $bill->warranty_start_date : (string) $bill->fecha;
        $storedStartDate = $bill->warranty_start_date ?? null;

        if ($startMode === 'today') {
            $today = now()->format('Y-m-d');
            $effectiveStartDate = $today;
            $storedStartDate = $today;
        } elseif ($startMode === 'original') {
            $effectiveStartDate = (string) $bill->fecha;
            $storedStartDate = null;
        } elseif (!empty($validated['warranty_start_date'])) {
            $effectiveStartDate = $validated['warranty_start_date'];
            $storedStartDate = ($validated['warranty_start_date'] === (string) $bill->fecha)
                ? null
                : $validated['warranty_start_date'];
        }

        if (Billing::hasWarrantyMonthsColumn()) {
            $oldMonths = $bill->effectiveWarrantyMonths(null, $warrantyCategory);
            if ((int) $bill->warranty_months !== $months) {
                $bill->warranty_months = $months;
                $hasChanges = true;

                $oldLabel = $oldMonths === 1 ? '1 mes' : "{$oldMonths} meses";
                $newLabel = $months === 1 ? '1 mes' : "{$months} meses";
                $this->createBitacoraEntry(
                    'UPDATE',
                    $bill->numero_factura ?? $bill->id,
                    'warranty_months',
                    "Valor Original: {$oldLabel}",
                    "Valor Nuevo: {$newLabel}"
                );
            }
            $persisted = true;
        }

        if (Billing::hasWarrantyStartDateColumn() && ($startMode !== null || array_key_exists('warranty_start_date', $validated))) {
            $oldStoredStart = $bill->warranty_start_date ? (string) $bill->warranty_start_date : null;
            if ($oldStoredStart !== $storedStartDate) {
                $oldDisplay = $oldStoredStart ?: (string) $bill->fecha;
                $newDisplay = $storedStartDate ?: (string) $bill->fecha;
                $bill->warranty_start_date = $storedStartDate;
                $hasChanges = true;

                $this->createBitacoraEntry(
                    'UPDATE',
                    $bill->numero_factura ?? $bill->id,
                    'warranty_start_date',
                    "Valor Original: {$oldDisplay}",
                    "Valor Nuevo: {$newDisplay}"
                );
            }
        }

        if ($hasChanges) {
            $bill->save();
        }

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'warranty_months' => $months,
                'warranty_days' => $months * 30,
                'warranty_category' => $warrantyCategory,
                'warranty_start_date' => $effectiveStartDate,
                'stored_start_date' => $storedStartDate,
                'persisted' => $persisted,
            ]);
        }

        return redirect()->back()->with('success', 'Vigencia de póliza de garantía actualizada.');
    }

    /**
     * Genera y transmite el PDF de la Póliza de Garantía (editable de 1 a 4 meses; por defecto: Motor 3m/90d, Caja 2m/60d, Cámara 1m/30d) utilizando DomPDF.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  string|int  $id  Identificador único de la factura.
     * @return \Illuminate\Http\Response|\Illuminate\Http\RedirectResponse
     */
    public function warrantyPdf(Request $request, $id)
    {
        $bill = Billing::with(['partida', 'secondPartida', 'billingRequests'])->findOrFail($id);

        $warrantyCategory = $bill->resolveWarrantyCategory();

        if (!$warrantyCategory) {
            return redirect()->back()->with('error', 'La póliza de garantía solo aplica para motores, cajas y cámaras.');
        }

        $overrideMonths = null;
        if ($request->filled('months') && is_numeric($request->query('months'))) {
            $overrideMonths = (int) $request->query('months');
        }

        $warrantyMonths = $bill->effectiveWarrantyMonths($overrideMonths, $warrantyCategory);
        $warrantyDays = $warrantyMonths * 30;

        $warrantyStartDate = !empty($bill->warranty_start_date) ? (string) $bill->warranty_start_date : (string) $bill->fecha;
        $startDateParam = trim((string) $request->query('start_date', ''));
        $startModeParam = trim((string) $request->query('start_mode', ''));

        if ($startDateParam !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDateParam)) {
            $warrantyStartDate = $startDateParam;
        } elseif ($startModeParam === 'today') {
            $warrantyStartDate = now()->format('Y-m-d');
        } elseif ($startModeParam === 'original') {
            $warrantyStartDate = (string) $bill->fecha;
        }

        $pdf = \PDF::loadView('reports.warranty', compact('bill', 'warrantyCategory', 'warrantyDays', 'warrantyMonths', 'warrantyStartDate'));
        $pdf->setPaper('letter', 'portrait');

        return $pdf->stream('Garantia-' . str_pad($bill->id, 6, '0', STR_PAD_LEFT) . '.pdf');
    }

    /**
     * Cierre Diario de Ventas: consolida facturas activas, anuladas, notas de crédito
     * y desglose por categoría (Motor, Caja, Cámara, Autoparte) para una fecha dada.
     */
    public function dailyClose(Request $request)
    {
        $dateInput = trim((string) $request->query('date', ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateInput)) {
            $dateInput = now()->format('Y-m-d');
        }

        $bills = Billing::with(['partida', 'secondPartida'])
            ->where(function ($q) use ($dateInput) {
                $q->where('fecha', 'like', $dateInput . '%')
                  ->orWhereDate('created_at', $dateInput);
            })
            ->orderBy('id', 'desc')
            ->get()
            ->filter(function ($b) use ($dateInput) {
                $fecha = trim((string) ($b->fecha ?? ''));
                if ($fecha !== '') {
                    return str_starts_with($fecha, $dateInput);
                }
                return $b->created_at && $b->created_at->format('Y-m-d') === $dateInput;
            })
            ->values();

        $reverseBills = ReverseBill::whereDate('created_at', $dateInput)
            ->orderBy('id', 'desc')
            ->get();

        $summary = [
            'active_count' => 0,
            'annulled_count' => 0,
            'reverse_count' => $reverseBills->count(),
            'big_bs' => 0.0,
            'iva_bs' => 0.0,
            'total_bs' => 0.0,
            'total_usd' => 0.0,
            'paid_bs' => 0.0,
            'paid_usd' => 0.0,
        ];

        $categories = [
            'MOTOR' => ['label' => 'Motores', 'count' => 0, 'total_bs' => 0.0, 'total_usd' => 0.0],
            'CAJA' => ['label' => 'Cajas', 'count' => 0, 'total_bs' => 0.0, 'total_usd' => 0.0],
            'CAMARA' => ['label' => 'Cámaras / Culatas', 'count' => 0, 'total_bs' => 0.0, 'total_usd' => 0.0],
            'AUTOPARTE' => ['label' => 'Autopartes / Otros', 'count' => 0, 'total_bs' => 0.0, 'total_usd' => 0.0],
        ];

        $mappedBills = $bills->map(function ($b) use (&$summary, &$categories) {
            $isAnulada = strtoupper((string) ($b->status ?? '')) === 'ANULADA';
            $bigBs = \App\Support\CurrencyParser::toFloat($b->big);
            $ivaBs = \App\Support\CurrencyParser::toFloat($b->iva);
            $totalBs = \App\Support\CurrencyParser::toFloat($b->precio_total);
            $paidBs = \App\Support\CurrencyParser::toFloat($b->bs);
            $paidUsd = \App\Support\CurrencyParser::toFloat($b->divisa);
            $rate = \App\Support\CurrencyParser::toFloat($b->value_divisa);
            $totalUsd = $rate > 0 ? round($totalBs / $rate, 2) : $paidUsd;

            $catKey = 'AUTOPARTE';
            $partida = $b->partida;
            if ($b->is_pair_camera || ($partida && $partida->is_camara)) {
                $catKey = 'CAMARA';
            } elseif ($partida && $partida->is_caja) {
                $catKey = 'CAJA';
            } elseif ($partida && $partida->is_motor) {
                $catKey = 'MOTOR';
            } else {
                $tipo = strtoupper((string) ($b->tipo_item ?? $partida?->tipo ?? ''));
                if (str_contains($tipo, 'CAMARA') || str_contains($tipo, 'CÁMARA') || str_contains($tipo, 'CULATA')) {
                    $catKey = 'CAMARA';
                } elseif (str_contains($tipo, 'CAJA')) {
                    $catKey = 'CAJA';
                } elseif (str_contains($tipo, 'MOTOR')) {
                    $catKey = 'MOTOR';
                }
            }

            if ($isAnulada) {
                $summary['annulled_count']++;
            } else {
                $summary['active_count']++;
                $summary['big_bs'] += $bigBs;
                $summary['iva_bs'] += $ivaBs;
                $summary['total_bs'] += $totalBs;
                $summary['total_usd'] += $totalUsd;
                $summary['paid_bs'] += $paidBs;
                $summary['paid_usd'] += $paidUsd;

                $categories[$catKey]['count']++;
                $categories[$catKey]['total_bs'] += $totalBs;
                $categories[$catKey]['total_usd'] += $totalUsd;
            }

            return [
                'id' => $b->id,
                'fecha' => $b->fecha,
                'hora' => $b->hora,
                'numero_factura' => $b->numero_factura,
                'numero_control' => $b->numero_control,
                'client_name' => $b->client_name,
                'client_cedula' => $b->client_cedula,
                'status' => $isAnulada ? 'ANULADA' : 'ACTIVA',
                'category' => $categories[$catKey]['label'],
                'item_label' => $partida
                    ? trim(($partida->codInv ? "[{$partida->codInv}] " : '') . "{$partida->tipo} {$partida->marca} {$partida->modelo}")
                    : ($b->observaciones ?: 'Ítem'),
                'big_bs' => round($bigBs, 2),
                'iva_bs' => round($ivaBs, 2),
                'total_bs' => round($totalBs, 2),
                'total_usd' => round($totalUsd, 2),
                'rate' => round($rate, 4),
            ];
        })->values();

        foreach (['big_bs', 'iva_bs', 'total_bs', 'total_usd', 'paid_bs', 'paid_usd'] as $k) {
            $summary[$k] = round($summary[$k], 2);
        }

        $categoryBreakdown = array_values(array_map(function ($cat) {
            $cat['total_bs'] = round($cat['total_bs'], 2);
            $cat['total_usd'] = round($cat['total_usd'], 2);
            return $cat;
        }, $categories));

        return inertia('Bill/DailyClose', [
            'date' => $dateInput,
            'summary' => $summary,
            'categories' => $categoryBreakdown,
            'bills' => $mappedBills,
            'reverseBills' => $reverseBills,
        ]);
    }
}