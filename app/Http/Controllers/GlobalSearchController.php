<?php

namespace App\Http\Controllers;

use App\Models\Billing;
use App\Models\BillingRequest;
use App\Models\Container;
use App\Models\Inventario;
use Illuminate\Http\Request;

class GlobalSearchController extends Controller
{
    /**
     * Búsqueda rápida global para la paleta Ctrl+K (respetando permisos del usuario).
     */
    public function search(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json(['items' => [], 'billings' => [], 'containers' => []]);
        }

        $user = auth()->user();
        $cleanQ = str_replace("'", '-', $q);
        $like = "%{$cleanQ}%";

        $items = [];
        if ($user && ($user->can('view partida') || $user->hasAnyRole(['Superusuario', 'SUPERUSUARIO', 'Administrador', 'ADMINISTRADOR']))) {
            $items = Inventario::with('container:id,cod,expediente')
                ->where(function ($query) use ($like, $cleanQ) {
                    $query->where('codInv', 'like', $like)
                        ->orWhere('serial', 'like', $like)
                        ->orWhere('marca', 'like', $like)
                        ->orWhere('modelo', 'like', $like)
                        ->orWhere('item', 'like', $like)
                        ->orWhere('expediente', 'like', $like);
                    if (ctype_digit($cleanQ)) {
                        $query->orWhere('id', (int) $cleanQ);
                    }
                })
                ->orderBy('id', 'desc')
                ->limit(6)
                ->get()
                ->map(fn ($inv) => [
                    'id' => $inv->id,
                    'title' => trim("{$inv->marca} {$inv->modelo}") ?: ($inv->item ?? "Ítem #{$inv->id}"),
                    'subtitle' => trim("{$inv->tipo} • Cód: " . ($inv->codInv ?: $inv->id) . ($inv->serial ? " • Serial: {$inv->serial}" : '')),
                    'badge' => $inv->status,
                    'url' => route('showInventario', $inv->id),
                ])
                ->values()
                ->all();
        }

        $billings = [];
        if ($user && ($user->can('view billing') || $user->hasAnyRole(['Superusuario', 'SUPERUSUARIO', 'Administrador', 'ADMINISTRADOR']))) {
            $billings = Billing::with('partida:id,marca,modelo,tipo')
                ->where(function ($query) use ($like) {
                    $query->where('numero_factura', 'like', $like)
                        ->orWhere('client_name', 'like', $like)
                        ->orWhere('client_cedula', 'like', $like);
                })
                ->orderBy('id', 'desc')
                ->limit(5)
                ->get()
                ->map(fn ($bill) => [
                    'id' => $bill->id,
                    'title' => 'Factura #' . ($bill->numero_factura ?: $bill->id) . ' — ' . ($bill->client_name ?: 'Sin cliente'),
                    'subtitle' => trim(($bill->client_cedula ? "RIF/CI: {$bill->client_cedula} • " : '') . ($bill->fecha ?: '') . ($bill->partida ? " • {$bill->partida->marca} {$bill->partida->modelo}" : '')),
                    'badge' => $bill->status ?: 'ACTIVA',
                    'url' => route('billing.pdf', $bill->id),
                    'external' => true,
                ])
                ->values()
                ->all();
        }

        $containers = [];
        if ($user && ($user->can('manage roles') || $user->hasAnyRole(['Superusuario', 'SUPERUSUARIO', 'Administrador', 'ADMINISTRADOR']))) {
            $containers = Container::where('cod', 'like', $like)
                ->orWhere('expediente', 'like', $like)
                ->orderBy('id', 'desc')
                ->limit(4)
                ->get()
                ->map(fn ($cont) => [
                    'id' => $cont->id,
                    'title' => "Contenedor {$cont->cod}",
                    'subtitle' => trim(($cont->expediente ? "Exp: {$cont->expediente} • " : '') . ($cont->fecha ?: '')),
                    'badge' => 'CONTENEDOR',
                    'url' => route('showContainer', $cont->id),
                ])
                ->values()
                ->all();
        }

        return response()->json([
            'items' => $items,
            'billings' => $billings,
            'containers' => $containers,
        ]);
    }

    /**
     * Autocompletado de clientes recurrentes a partir del historial de facturas y solicitudes.
     */
    public function clientLookup(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json([]);
        }

        $like = "%{$q}%";

        $fromBills = Billing::select('client_name', 'client_cedula', 'client_phone', 'client_address', 'client_email')
            ->where(function ($query) use ($like) {
                $query->where('client_cedula', 'like', $like)
                    ->orWhere('client_name', 'like', $like);
            })
            ->whereNotNull('client_name')
            ->where('client_name', '!=', '')
            ->orderBy('id', 'desc')
            ->limit(25)
            ->get();

        $fromRequests = BillingRequest::select('client_name', 'client_cedula', 'client_phone', 'client_address', 'client_email')
            ->where(function ($query) use ($like) {
                $query->where('client_cedula', 'like', $like)
                    ->orWhere('client_name', 'like', $like);
            })
            ->whereNotNull('client_name')
            ->where('client_name', '!=', '')
            ->orderBy('id', 'desc')
            ->limit(25)
            ->get();

        $merged = [];
        foreach ($fromBills->concat($fromRequests) as $row) {
            $key = strtoupper(trim((string) ($row->client_cedula ?: $row->client_name)));
            if ($key === '') {
                continue;
            }
            if (!isset($merged[$key])) {
                $merged[$key] = [
                    'client_name' => $row->client_name,
                    'client_cedula' => $row->client_cedula ?? '',
                    'client_phone' => $row->client_phone ?? '',
                    'client_address' => $row->client_address ?? '',
                    'client_email' => $row->client_email ?? '',
                    'purchases' => 1,
                ];
            } else {
                $merged[$key]['purchases']++;
                if (empty($merged[$key]['client_phone']) && !empty($row->client_phone)) {
                    $merged[$key]['client_phone'] = $row->client_phone;
                }
                if (empty($merged[$key]['client_address']) && !empty($row->client_address)) {
                    $merged[$key]['client_address'] = $row->client_address;
                }
                if (empty($merged[$key]['client_email']) && !empty($row->client_email)) {
                    $merged[$key]['client_email'] = $row->client_email;
                }
            }
        }

        return response()->json(array_slice(array_values($merged), 0, 8));
    }
}
