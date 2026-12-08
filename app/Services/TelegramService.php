<?php

namespace App\Services;

use App\Jobs\SendTelegramMessageJob;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramService
{
    /**
     * Despacha un mensaje al grupo de Telegram configurado (asíncrono cuando la cola no es sync).
     */
    public static function sendMessage(string $message): bool
    {
        $token = config('services.telegram.bot_token');
        $chatId = config('services.telegram.chat_id');

        if (!$token || !$chatId) {
            Log::warning('Telegram notification skipped: services.telegram.bot_token or chat_id not configured');
            return false;
        }

        if (config('queue.default') === 'sync') {
            return self::sendNow($message);
        }

        SendTelegramMessageJob::dispatch($message);
        return true;
    }

    /**
     * Ejecuta el envío HTTP inmediato hacia la API de Telegram.
     */
    public static function sendNow(string $message): bool
    {
        $token = config('services.telegram.bot_token');
        $chatId = config('services.telegram.chat_id');

        if (!$token || !$chatId) {
            Log::warning('Telegram notification skipped: services.telegram.bot_token or chat_id not configured');
            return false;
        }

        try {
            $response = Http::connectTimeout(3)->timeout(5)->post("https://api.telegram.org/bot{$token}/sendMessage", [
                'chat_id' => $chatId,
                'text' => $message,
                'parse_mode' => 'HTML',
            ]);

            if ($response->successful()) {
                return true;
            }

            Log::error('Telegram API error: ' . $response->body());
            return false;
        } catch (\Throwable $e) {
            Log::error('Telegram notification exception: ' . $e->getMessage());
            return false;
        }
    }
}
