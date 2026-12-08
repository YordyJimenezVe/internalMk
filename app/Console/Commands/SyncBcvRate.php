<?php

namespace App\Console\Commands;

use App\Services\BcvRateService;
use Illuminate\Console\Command;

class SyncBcvRate extends Command
{
    protected $signature = 'bcv:sync {--force : Forzar sincronización ignorando la ventana horaria}';

    protected $description = 'Sincroniza la tasa oficial BCV desde bcv.org.ve y actualiza la base de datos y caché';

    public function handle(BcvRateService $bcvService): int
    {
        $rate = $bcvService->syncFromOfficialSource((bool) $this->option('force'));

        if ($rate > 0) {
            $this->info("Tasa BCV vigente: Bs. {$rate}");
            return self::SUCCESS;
        }

        $this->warn('No se pudo obtener una tasa BCV válida.');
        return self::FAILURE;
    }
}
