<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\BillingRequest;
use Inertia\Inertia;

/**
 * Controlador para la gestión de Solicitudes de Facturación.
 * 
 * Permite a los vendedores y mecánicos solicitar el proceso de facturación
 * de artículos del inventario al departamento administrativo (Facturación),
 * gestionando el flujo desde la solicitud inicial con datos del cliente y captura de cédula
 * hasta su procesamiento por lotes y posterior conversión en factura de venta.
 */
class BillingRequestController extends Controller
{
    /**
     * Muestra la bandeja de solicitudes de facturación pendientes.
     *
     * @return \Inertia\Response
     */
    public function index()
    {
        $requests = BillingRequest::with(['inventario.container', 'partida.container', 'secondInventario.container', 'secondPartida.container', 'user'])
            ->where('status', 'pending')
            ->orderBy('created_at', 'desc')
            ->get();

        $requests->each(function ($req) {
            $item = $req->inventario ?: $req->partida;
            if ($item) {
                $item->serial_image_url = $item->serial_image_path ? asset('storage/' . $item->serial_image_path) : null;
            }
        });

        return inertia('BillingRequest/Index', [
            'requests' => $requests
        ]);
    }

    /**
     * Registra una nueva solicitud de facturación para una partida del inventario.
     * 
     * Admite y almacena opcionalmente un archivo de captura de cédula del cliente.
     *
     * @param  \Illuminate\Http\Request  $request  Petición HTTP con datos del cliente y montos solicitados.
     * @return \Illuminate\Http\RedirectResponse
     */
    public function store(Request $request)
    {
        $request->validate([
            'partida_id' => 'required|exists:inventarios,id',
            'second_partida_id' => 'nullable|exists:inventarios,id',
            'quantity' => 'required|integer|min:1',
            'price' => 'required|numeric',
            'tasa_bcv' => 'nullable|numeric|min:0',
            'fecha_tasa_bcv' => 'nullable|date',
            'client_cedula_file' => 'nullable|image|max:2048',
            'client_name' => 'nullable|string|max:255',
            'client_cedula' => 'nullable|string|max:20',
            'client_phone' => 'nullable|string|max:30',
            'client_address' => 'nullable|string|max:500',
            'client_email' => 'nullable|email|max:255',
            'serial' => 'nullable|string|max:255',
            'serial_file' => 'nullable|image|max:2048',
            'observation' => 'nullable|string|max:1000',
        ]);

        $cedulaFilePath = null;
        if ($request->hasFile('client_cedula_file')) {
            $cedulaFilePath = \App\Helpers\ImageHelper::compressAndStore($request->file('client_cedula_file'), 'billing_captures');
        }

        $serialPath = null;
        if ($request->hasFile('serial_file')) {
            $serialPath = \App\Helpers\ImageHelper::compressAndStore($request->file('serial_file'), 'serial_captures');
        }

        $txResult = \Illuminate\Support\Facades\DB::transaction(function () use ($request, $cedulaFilePath, $serialPath) {
            $partida = \App\Models\Inventario::where('id', $request->partida_id)->lockForUpdate()->firstOrFail();

            if (in_array($partida->status, ['INOPERATIVO-DESARMADO', 'USO INTERNO'], true)) {
                return ['error_field' => 'partida_id', 'error_msg' => 'No se puede facturar un ítem inoperativo, desarmado o de uso interno.'];
            }

            if ($partida->status === 'VENDIDO') {
                return ['error_field' => 'partida_id', 'error_msg' => 'Este artículo ya fue vendido anteriormente.'];
            }

            $hasPendingRequest = BillingRequest::where('status', 'pending')
                ->where(function ($q) use ($partida) {
                    $q->where('partida_id', $partida->id)
                      ->orWhere('second_partida_id', $partida->id);
                })
                ->exists();

            if ($hasPendingRequest) {
                return ['error_field' => 'partida_id', 'error_msg' => 'Ya existe una solicitud de facturación pendiente para este artículo.'];
            }

            $hasActiveBilling = \App\Models\Billing::where(function ($q) use ($partida) {
                    $q->where('partida_id', $partida->id)
                      ->orWhere('second_partida_id', $partida->id);
                })
                ->where(function ($q) {
                    $q->whereNull('status')->orWhere('status', '!=', 'ANULADA');
                })
                ->exists();

            if ($hasActiveBilling) {
                return ['error_field' => 'partida_id', 'error_msg' => 'Este artículo ya tiene una venta activa registrada.'];
            }

            $secondPartida = null;
            if ($request->filled('second_partida_id')) {
                $secondPartida = \App\Models\Inventario::where('id', $request->second_partida_id)->lockForUpdate()->first();
                if ($secondPartida && in_array($secondPartida->status, ['INOPERATIVO-DESARMADO', 'USO INTERNO', 'VENDIDO'], true)) {
                    return ['error_field' => 'second_partida_id', 'error_msg' => 'La segunda cámara seleccionada no se encuentra disponible (Estatus: ' . $secondPartida->status . ').'];
                }
                if ($secondPartida) {
                    $secondHasPending = BillingRequest::where('status', 'pending')
                        ->where(function ($q) use ($secondPartida) {
                            $q->where('partida_id', $secondPartida->id)
                              ->orWhere('second_partida_id', $secondPartida->id);
                        })
                        ->exists();
                    if ($secondHasPending) {
                        return ['error_field' => 'second_partida_id', 'error_msg' => 'La segunda cámara seleccionada ya tiene una solicitud de facturación pendiente.'];
                    }
                }
            }

            $billingRequest = BillingRequest::create([
                'partida_id' => $request->partida_id,
                'second_partida_id' => $request->second_partida_id,
                'user_id' => auth()->id(),
                'quantity' => $request->quantity,
                'price' => $request->price,
                'tasa_bcv' => $request->tasa_bcv,
                'fecha_tasa_bcv' => $request->fecha_tasa_bcv,
                'client_name' => $request->client_name ? strip_tags($request->client_name) : null,
                'client_cedula' => $request->client_cedula ? strip_tags($request->client_cedula) : null,
                'client_cedula_file' => $cedulaFilePath,
                'client_phone' => $request->client_phone ? strip_tags($request->client_phone) : null,
                'client_address' => $request->client_address ? strip_tags($request->client_address) : null,
                'client_email' => $request->client_email ? strip_tags($request->client_email) : null,
                'status' => 'pending',
                'observation' => $request->observation ? strip_tags($request->observation) : null,
            ]);

            $partida->price_sale = $request->price;
            if ($request->filled('serial')) {
                $cleanSerial = strip_tags($request->serial);
                $upperSerial = strtoupper($cleanSerial);
                if (!in_array($upperSerial, ['S/S', 'SIN SERIAL', 'NO APARENTE SERIAL', 'NO APARENTA SERIAL'])) {
                    $partida->serial = $cleanSerial;
                }
            }
            if ($serialPath) {
                $partida->serial_image_path = $serialPath;
            }
            $partida->saveQuietly();

            return [
                'billingRequest' => $billingRequest,
                'partida' => $partida,
                'secondPartida' => $secondPartida,
            ];
        });

        if (!empty($txResult['error_field'])) {
            return redirect()->back()->withErrors([$txResult['error_field'] => $txResult['error_msg']]);
        }

        $billingRequest = $txResult['billingRequest'];
        $partida = $txResult['partida'];
        $secondPartida = $txResult['secondPartida'];

        // Notify billing and admin users
        $usersToNotify = \App\Models\User::all()->filter(function ($u) {
            $rol = strtolower($u->rol ?? '');
            if (str_contains($rol, 'fact') || str_contains($rol, 'admin') || str_contains($rol, 'super') || str_contains($rol, 'conta')) {
                return true;
            }
            if ($u->hasAnyRole(['Superusuario', 'SUPERUSUARIO', 'Administrador', 'ADMINISTRADOR', 'Facturacion', 'FACTURACION', 'Contador', 'CONTADOR'])) {
                return true;
            }
            if ($u->can('manage billing') || $u->can('view billing')) {
                return true;
            }
            return false;
        });

        $clientName = $request->client_name ? strip_tags($request->client_name) : 'No especificado';

        $itemDisplay = $secondPartida 
            ? "Par de Cámaras: {$partida->marca} {$partida->modelo} (L + R)"
            : ($partida ? $partida->marca . ' ' . $partida->modelo : 'Item');

        $notification = new \App\Notifications\SystemAlertNotification(
            'Nueva Solicitud',
            "El asesor " . auth()->user()->name . " solicitó facturar: " . $itemDisplay . " (Cliente: {$clientName}) por $" . number_format($request->price, 2),
            route('billing.requests.index'),
            'fa-file-circle-exclamation',
            'amber',
            ['billing_request_id' => $billingRequest->id]
        );

        foreach ($usersToNotify as $userToNotify) {
            $userToNotify->notify($notification);
        }

        // Also notify the requesting advisor if they are not already in $usersToNotify
        if (auth()->check() && !$usersToNotify->contains('id', auth()->id())) {
            $advisorNotif = new \App\Notifications\SystemAlertNotification(
                'Solicitud Enviada',
                "Has solicitado facturar: {$itemDisplay} (Cliente: {$clientName}) por $" . number_format($request->price, 2) . ". Pendiente por procesar.",
                route('billing.requests.index'),
                'fa-paper-plane',
                'indigo',
                ['billing_request_id' => $billingRequest->id, 'type' => 'advisor_request_sent']
            );
            auth()->user()->notify($advisorNotif);
        }

        // Notify via Telegram Group
        if ($secondPartida) {
            $itemName = "PAR DE CÁMARAS: {$partida->marca} {$partida->modelo} (L + R) [Items #{$partida->codInv} y #{$secondPartida->codInv}]";
        } else {
            $itemName = $partida ? "{$partida->marca} {$partida->modelo}" : 'Ítem';
        }
        $vendedor = auth()->user()->name;
        
        $telegramMessage = "🔔 <b>Nueva Solicitud de Facturación</b>\n\n"
            . "👤 <b>Asesor:</b> {$vendedor}\n"
            . "📦 <b>Artículo:</b> {$itemName}\n"
            . "👤 <b>Cliente:</b> {$clientName}\n\n"
            . "🔗 <a href=\"" . route('billing.requests.index') . "\">Ver bandeja de facturación</a>";

        \App\Services\TelegramService::sendMessage($telegramMessage);

        return redirect()->back()->with('success', 'Solicitud enviada correctamente.');
    }

    /**
     * Procesa y factura por lotes las solicitudes de facturación seleccionadas.
     * 
     * Genera automáticamente las facturas asociadas a cada solicitud pendiente,
     * descuenta/actualiza el inventario si el stock llega a cero, y marca
     * las solicitudes como procesadas ('processed').
     *
     * @param  \Illuminate\Http\Request  $request  Petición HTTP con el array de IDs de solicitudes a procesar.
     * @return \Illuminate\Http\RedirectResponse
     */
    public function process(Request $request)
    {
        $request->validate([
            'request_ids' => 'required|array',
            'request_ids.*' => 'exists:billing_requests,id',
        ]);

        $createdBillingIds = [];
        $createdWarrantyIds = [];

        foreach ($request->request_ids as $id) {
            $processedItem = \Illuminate\Support\Facades\DB::transaction(function () use ($id) {
                $billingRequest = BillingRequest::where('id', $id)->lockForUpdate()->first();
                if (!$billingRequest || $billingRequest->status !== 'pending') {
                    return null;
                }

                $partida = \App\Models\Inventario::where('id', $billingRequest->partida_id)->lockForUpdate()->first();
                if (!$partida) {
                    return null;
                }

                $hasActiveBilling = \App\Models\Billing::where(function ($q) use ($partida) {
                        $q->where('partida_id', $partida->id)
                          ->orWhere('second_partida_id', $partida->id);
                    })
                    ->where(function ($q) {
                        $q->whereNull('status')->orWhere('status', '!=', 'ANULADA');
                    })
                    ->exists();

                if ($hasActiveBilling || in_array($partida->status, ['VENDIDO', 'INOPERATIVO-DESARMADO', 'USO INTERNO'], true)) {
                    return null; // Skip if already sold, inoperative/disassembled or internal use
                }

                // 1. Create Billing Record (Sale Log) con montos consistentes en Bs y USD
                $quantity = max(1, (int) ($billingRequest->quantity ?? 1));
                $unitUsd = (float) ($billingRequest->price ?? 0);
                $totalUsd = round($unitUsd * $quantity, 2);
                $latestRate = app(\App\Services\BcvRateService::class)->getLatestRate();
                $pricingService = app(\App\Services\PricingService::class);
                $registeredRate = $pricingService->resolveRate($partida, $latestRate);
                $bcvRate = ($billingRequest->tasa_bcv && (float) $billingRequest->tasa_bcv > 0)
                    ? (float) $billingRequest->tasa_bcv
                    : $registeredRate;
                $declaredUsd = $pricingService->calculateDeclaredUsdForBilling($partida, $bcvRate);
                $baseUsd = $declaredUsd > 0 ? $declaredUsd : $totalUsd;

                $usingRegisteredRate = $registeredRate > 0 && abs($bcvRate - $registeredRate) < 0.0001;
                $storedPriceBs = (float) ($partida->price ?? 0);
                $bigBs = ($usingRegisteredRate && $storedPriceBs > 0)
                    ? round($storedPriceBs, 2)
                    : ($bcvRate > 0 ? round($baseUsd * $bcvRate, 2) : 0.0);
                $ivaBs = round($bigBs * 0.16, 2);
                $totalBs = round($bigBs + $ivaBs, 2);

                $newBill = \App\Models\Billing::create([
                    'fecha' => now()->format('Y-m-d'),
                    'hora' => now()->format('H:i:s'),
                    'partida_id' => $partida->id,
                    'second_partida_id' => $billingRequest->second_partida_id,
                    'big' => number_format($bigBs, 2, ',', '.'),
                    'iva' => number_format($ivaBs, 2, ',', '.'),
                    'igtf' => '0,00',
                    'value_divisa' => $bcvRate > 0 ? number_format($bcvRate, 4, '.', '') : null,
                    'precio_total' => number_format($totalBs, 2, ',', '.'),
                    'total' => $totalUsd,
                    'status' => 'ACTIVA',
                    'user_id' => auth()->id(),
                    'client_name' => $billingRequest->client_name,
                    'client_cedula' => $billingRequest->client_cedula,
                    'client_phone' => $billingRequest->client_phone,
                    'client_address' => $billingRequest->client_address,
                    'client_email' => $billingRequest->client_email,
                    'bs' => '0,00',
                    'divisa' => $totalUsd,
                    'observaciones' => $billingRequest->observation,
                ]);

                // 2. Update Partida Status
                $partida->update([
                    'status' => 'VENDIDO',
                    'price_sale' => $totalUsd,
                ]);

                // If it was a pair of cameras, mark the second camera as VENDIDO as well!
                if ($billingRequest->second_partida_id) {
                    $secondPartida = \App\Models\Inventario::where('id', $billingRequest->second_partida_id)->lockForUpdate()->first();
                    if ($secondPartida && $secondPartida->status !== 'VENDIDO') {
                        $secondPartida->update(['status' => 'VENDIDO', 'price_sale' => 0]);
                    }
                }

                // 3. Mark Request as Processed
                $billingRequest->update(['status' => 'processed']);

                return [
                    'billingRequest' => $billingRequest,
                    'partida' => $partida,
                    'newBill' => $newBill,
                ];
            });

            if (!$processedItem) {
                continue;
            }

            $billingRequest = $processedItem['billingRequest'];
            $partida = $processedItem['partida'];
            $newBill = $processedItem['newBill'];

            // Mark pending request notifications as read for all users
            \Illuminate\Support\Facades\DB::table('notifications')
                ->where(function($query) use ($id) {
                    $query->where('data->billing_request_id', $id)
                          ->orWhere('data', 'like', '%"billing_request_id":' . $id . '%');
                })
                ->whereNull('read_at')
                ->update(['read_at' => now()]);

            // Notify the advisor/seller that their request was successfully billed
            if ($billingRequest->user_id) {
                $seller = \App\Models\User::find($billingRequest->user_id);
                if ($seller) {
                    $itemDesc = $billingRequest->second_partida_id 
                        ? "Par de C?maras: {$partida->marca} {$partida->modelo} (L + R)"
                        : ($partida ? "{$partida->marca} {$partida->modelo}" : '?tem');
                    $clientLabel = $billingRequest->client_name ? " (Cliente: {$billingRequest->client_name})" : '';
                    $sellerNotification = new \App\Notifications\SystemAlertNotification(
                        '?Solicitud Facturada!',
                        "Tu solicitud para {$itemDesc}{$clientLabel} fue facturada exitosamente con la Nota #{$newBill->id}.",
                        route('billing.pdf', $newBill->id),
                        'fa-file-invoice-dollar',
                        'emerald',
                        ['bill_id' => $newBill->id, 'type' => 'billing_processed']
                    );
                    $seller->notify($sellerNotification);
                }
            }

            // Collect IDs
            $createdBillingIds[] = $newBill->id;

            $tipo = strtoupper($newBill->tipo_item ?? ($partida->tipo ?? ''));
            if (str_contains($tipo, 'MOTOR')) {
                $createdWarrantyIds[] = $newBill->id;
            }
        }

        return redirect()->back()
            ->with('success', 'Solicitudes procesadas y ventas registradas.')
            ->with('billing_ids', $createdBillingIds)
            ->with('warranty_ids', $createdWarrantyIds);
    }

    /**
     * Actualiza la información (cantidad, precio, datos del cliente) de una solicitud pendiente.
     *
     * @param  \Illuminate\Http\Request  $request  Petición HTTP con los datos modificados.
     * @param  string|int  $id  Identificador único de la solicitud a actualizar.
     * @return \Illuminate\Http\RedirectResponse
     */
    public function update(Request $request, $id)
    {
        $billingRequest = BillingRequest::findOrFail($id);

        $request->validate([
            'quantity' => 'required|integer|min:1',
            'price' => 'required|numeric',
            'tasa_bcv' => 'nullable|numeric|min:0',
            'fecha_tasa_bcv' => 'nullable|date',
            'client_name' => 'nullable|string|max:255',
            'client_cedula' => 'nullable|string|max:20',
            'client_phone' => 'nullable|string|max:30',
            'client_address' => 'nullable|string|max:500',
            'client_email' => 'nullable|email|max:255',
            'serial' => 'nullable|string|max:255',
            'observation' => 'nullable|string|max:1000',
        ]);

        $billingRequest->update($request->only([
            'quantity', 'price', 'tasa_bcv', 'fecha_tasa_bcv', 'client_name', 'client_cedula',
            'client_phone', 'client_address', 'client_email', 'observation'
        ]));

        $partida = $billingRequest->inventario;
        if ($partida) {
            if ($request->has('price')) {
                $partida->price_sale = $request->price;
            }
            if ($request->filled('serial')) {
                $cleanSerial = strip_tags($request->serial);
                $upperSerial = strtoupper($cleanSerial);
                if (!in_array($upperSerial, ['S/S', 'SIN SERIAL', 'NO APARENTE SERIAL', 'NO APARENTA SERIAL'])) {
                    $partida->serial = $cleanSerial;
                }
            }
            $partida->saveQuietly();
        }

        return redirect()->back()->with('success', 'Solicitud actualizada.');
    }

    /**
     * Consulta la tasa oficial BCV registrada para una fecha dada (o la más cercana).
     */
    public function getRateByDate(Request $request)
    {
        $date = $request->input('date');
        if (!$date) {
            $latest = \App\Models\ExchangeRate::where('source', 'BCV')->latest()->first();
            return response()->json([
                'rate' => $latest ? (float) $latest->rate : 0,
                'source' => 'latest'
            ]);
        }

        // 1. Buscar en la BD local exactamente en ese día
        $rateRecord = \App\Models\ExchangeRate::where('source', 'BCV')
            ->whereDate('created_at', $date)
            ->latest()
            ->first();

        if ($rateRecord) {
            return response()->json([
                'rate' => (float) $rateRecord->rate,
                'source' => 'db_exact',
                'date' => $date,
            ]);
        }

        // 2. Si no hay exacta, buscar la más cercana hacia atrás
        $nearestRecord = \App\Models\ExchangeRate::where('source', 'BCV')
            ->whereDate('created_at', '<=', $date)
            ->latest()
            ->first();

        if ($nearestRecord) {
            return response()->json([
                'rate' => (float) $nearestRecord->rate,
                'source' => 'db_nearest',
                'date' => $nearestRecord->created_at->format('Y-m-d'),
            ]);
        }

        // 3. Fallback a la última conocida
        $latest = \App\Models\ExchangeRate::where('source', 'BCV')->latest()->first();
        return response()->json([
            'rate' => $latest ? (float) $latest->rate : 0,
            'source' => 'db_latest'
        ]);
    }

    /**
     * Elimina una solicitud de facturación específica.
     *
     * @param  string|int  $id  Identificador único de la solicitud a eliminar.
     * @return \Illuminate\Http\RedirectResponse
     */
    public function destroy($id)
    {
        $billingRequest = BillingRequest::findOrFail($id);

        // Delete notifications for ALL users since the request is deleted/rejected!
        \Illuminate\Support\Facades\DB::table('notifications')
            ->where(function($query) use ($id) {
                $query->where('data->billing_request_id', $id)
                      ->orWhere('data', 'like', '%"billing_request_id":' . $id . '%');
            })
            ->delete();

        $billingRequest->delete();

        return redirect()->back()->with('success', 'Solicitud eliminada.');
    }
}
