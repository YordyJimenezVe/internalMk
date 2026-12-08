<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BillingRequest extends Model
{
        protected $fillable = [
        'partida_id',
        'second_partida_id',
        'user_id',
        'quantity',
        'price',
        'tasa_bcv',
        'fecha_tasa_bcv',
        'client_name',
        'client_cedula',
        'client_cedula_file',
        'client_phone',
        'client_address',
        'client_email',
        'status',
        'observation',
    ];

    protected $appends = [
        'is_pair_camera',
    ];

    public function getIsPairCameraAttribute()
    {
        return !empty($this->second_partida_id);
    }

    public function secondInventario()
    {
        return $this->belongsTo(Inventario::class, 'second_partida_id');
    }

    public function secondPartida()
    {
        return $this->belongsTo(Inventario::class, 'second_partida_id');
    }

    public function inventario()
    {
        return $this->belongsTo(Inventario::class, 'partida_id');
    }

    public function inventarios()
    {
        return $this->belongsTo(Inventario::class, 'partida_id');
    }

    public function partida()
    {
        return $this->belongsTo(Inventario::class, 'partida_id');
    }

    public function partidas()
    {
        return $this->belongsTo(Inventario::class, 'partida_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public static function cleanupNotificationsForRequest(int $requestId): void
    {
        \Illuminate\Support\Facades\DB::table('notifications')
            ->where(function ($query) use ($requestId) {
                $query->where('data->billing_request_id', $requestId)
                      ->orWhere('data', 'like', '%"billing_request_id":' . $requestId . '%');
            })
            ->whereNull('read_at')
            ->update(['read_at' => now()]);
    }

    public static function cleanupNotifications()
    {
        // Limpiar únicamente solicitudes procesadas recientes (últimos 7 días) con notificaciones sin leer
        $recentProcessedIds = self::where('status', 'processed')
            ->where('updated_at', '>=', now()->subDays(7))
            ->pluck('id')
            ->toArray();

        if (empty($recentProcessedIds)) {
            return;
        }

        foreach ($recentProcessedIds as $requestId) {
            self::cleanupNotificationsForRequest((int) $requestId);
        }
    }
}
