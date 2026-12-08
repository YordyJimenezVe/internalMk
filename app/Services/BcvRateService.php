<?php

namespace App\Services;

use App\Models\ExchangeRate;
use Carbon\Carbon;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\DomCrawler\Crawler;

class BcvRateService
{
    public const CACHE_KEY = 'bcv_latest_rate';
    public const CACHE_TTL_SECONDS = 300;

    /**
     * Devuelve la última tasa BCV registrada en caché/BD sin bloquear el request con HTTP externo.
     */
    public function getLatestRate(): float
    {
        return (float) Cache::remember(self::CACHE_KEY, self::CACHE_TTL_SECONDS, function () {
            $rate = ExchangeRate::where('source', 'BCV')->latest()->value('rate');
            return $rate ? (float) $rate : 0.0;
        });
    }

    /**
     * Limpia el caché de la tasa BCV (llamar cuando se inserta una nueva tasa).
     */
    public function clearCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Sincroniza la tasa oficial BCV desde https://www.bcv.org.ve/ con lock distribuido,
     * verificación TLS por defecto y registro de errores.
     */
    public function syncFromOfficialSource(bool $force = false): float
    {
        $latestRate = ExchangeRate::where('source', 'BCV')->latest()->first();
        $currentRate = $latestRate ? (float) $latestRate->rate : 0.0;

        if (!$force && !$this->shouldRefresh($latestRate)) {
            return $currentRate;
        }

        $lock = Cache::lock('bcv_rate_sync_lock', 30);
        if (!$lock->get()) {
            return $currentRate;
        }

        try {
            $newTasa = $this->fetchOfficialRate();
            if ($newTasa !== null && $newTasa > 0) {
                ExchangeRate::create(['rate' => $newTasa, 'source' => 'BCV']);
                $this->clearCache();
                return $newTasa;
            }
        } catch (\Throwable $e) {
            Log::warning('No se pudo sincronizar la tasa BCV oficial: ' . $e->getMessage());
        } finally {
            $lock->release();
        }

        return $currentRate;
    }

    /**
     * Determina si corresponde actualizar según las ventanas BCV (9:00 AM y 2:00 PM).
     */
    public function shouldRefresh(?ExchangeRate $latestRate): bool
    {
        if (!$latestRate || !$latestRate->created_at) {
            return true;
        }

        $now = Carbon::now();
        $today = Carbon::today();
        $nineAm = $today->copy()->setHour(9)->setMinute(0);
        $twoPm = $today->copy()->setHour(14)->setMinute(0);

        if ($now->greaterThanOrEqualTo($twoPm)) {
            return $latestRate->created_at->lessThan($twoPm);
        }

        if ($now->greaterThanOrEqualTo($nineAm)) {
            return $latestRate->created_at->lessThan($nineAm);
        }

        return false;
    }

    /**
     * Descarga y parsea el valor del dólar en bcv.org.ve con TLS verificado.
     */
    protected function fetchOfficialRate(): ?float
    {
        $verifySsl = (bool) config('services.bcv.verify_ssl', true);

        $client = new Client([
            'verify' => $verifySsl,
            'timeout' => 8,
            'connect_timeout' => 5,
            'headers' => [
                'User-Agent' => 'Mozilla/5.0 (compatible; InternalMk/1.0)',
                'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            ],
        ]);

        $response = $client->request('GET', 'https://www.bcv.org.ve/');
        $html = $response->getBody()->getContents();
        $crawler = new Crawler($html);
        $tasaRaw = trim($crawler->filter('#dolar strong')->text());
        $parsed = (float) str_replace(',', '.', $tasaRaw);

        return $parsed > 0 ? $parsed : null;
    }
}
