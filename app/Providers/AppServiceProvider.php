<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        \App\Models\User::observe(\App\Observers\GeneralObserver::class);
        \App\Models\Inventario::observe(\App\Observers\GeneralObserver::class);
        \App\Models\Billing::observe(\App\Observers\GeneralObserver::class);
        \App\Models\Maintenance::observe(\App\Observers\GeneralObserver::class);

        // Directorios temporales privados dentro de storage/framework (permisos seguros 0755)
        $fontPath = storage_path('framework/dompdf_fonts');
        if (!is_dir($fontPath)) {
            @mkdir($fontPath, 0755, true);
        }
        if (!is_dir($fontPath) || !is_writable($fontPath)) {
            $fontPath = sys_get_temp_dir() . '/internalmk_dompdf_fonts';
            if (!is_dir($fontPath)) {
                @mkdir($fontPath, 0750, true);
            }
        }

        $excelTempPath = storage_path('framework/laravel-excel');
        if (!is_dir($excelTempPath)) {
            @mkdir($excelTempPath, 0755, true);
        }
        if (!is_dir($excelTempPath) || !is_writable($excelTempPath)) {
            $excelTempPath = sys_get_temp_dir();
        }

        config([
            'dompdf.options.font_dir' => $fontPath,
            'dompdf.options.font_cache' => $fontPath,
            'excel.temporary_files.local_path' => $excelTempPath,
        ]);
    }
}
