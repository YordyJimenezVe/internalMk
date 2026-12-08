<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import { ref } from 'vue';
import { router, Link } from '@inertiajs/vue3';

const props = defineProps({
    date: String,
    summary: Object,
    categories: Array,
    bills: Array,
    reverseBills: Array,
});

const selectedDate = ref(props.date || new Date().toISOString().split('T')[0]);
const loadingDate = ref(false);

const onDateChange = () => {
    if (!selectedDate.value) return;
    loadingDate.value = true;
    router.get(route('billing.daily_close'), { date: selectedDate.value }, {
        preserveState: true,
        replace: true,
        onFinish: () => {
            loadingDate.value = false;
        },
    });
};

const goToday = () => {
    const now = new Date();
    const y = now.getFullYear();
    const m = String(now.getMonth() + 1).padStart(2, '0');
    const d = String(now.getDate()).padStart(2, '0');
    selectedDate.value = `${y}-${m}-${d}`;
    onDateChange();
};

const formatBs = (val) => {
    return new Intl.NumberFormat('es-VE', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    }).format(Number(val || 0));
};

const formatUsd = (val) => {
    return new Intl.NumberFormat('en-US', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    }).format(Number(val || 0));
};

const printReport = () => {
    window.print();
};
</script>

<template>
    <AppLayout title="Cierre Diario de Ventas">
        <template #header>
            <div class="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 print:hidden">
                <div>
                    <h2 class="font-black text-2xl text-gray-800 dark:text-white leading-tight flex items-center">
                        <i class="fa-solid fa-cash-register mr-3 text-emerald-500"></i>Cierre Diario de Ventas
                    </h2>
                    <p class="text-xs font-semibold text-gray-500 dark:text-gray-400 mt-1">
                        Consolidado diario de facturación, IVA, totales Bs/USD, categorías y notas de crédito
                    </p>
                </div>
                <div class="flex items-center gap-2">
                    <Link
                        :href="route('billing')"
                        class="px-4 py-2 rounded-xl bg-gray-100 dark:bg-gray-700 hover:bg-gray-200 dark:hover:bg-gray-600 text-gray-700 dark:text-gray-200 text-xs font-bold transition-colors flex items-center gap-2"
                    >
                        <i class="fa-solid fa-arrow-left"></i> Historial
                    </Link>
                    <button
                        type="button"
                        @click="printReport"
                        class="px-4 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-bold shadow-md transition-colors flex items-center gap-2"
                    >
                        <i class="fa-solid fa-print"></i> Imprimir Cierre
                    </button>
                </div>
            </div>
        </template>

        <div class="py-8 bg-gray-50 dark:bg-gray-900 min-h-screen transition-colors">
            <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-6">
                <!-- Print Header (only visible when printing) -->
                <div class="hidden print:block border-b-2 border-gray-800 pb-3 mb-4">
                    <h1 class="text-xl font-black uppercase">Cierre Diario de Ventas — Maikel C.A.</h1>
                    <p class="text-xs font-semibold text-gray-600">Fecha de cierre: {{ date }}</p>
                </div>

                <!-- Date Picker Control Bar -->
                <div class="bg-white dark:bg-gray-800 p-5 rounded-2xl shadow-sm border border-gray-100 dark:border-gray-700 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4 print:hidden">
                    <div class="flex flex-wrap items-center gap-3">
                        <label for="close-date" class="text-xs font-black uppercase tracking-wider text-gray-500 dark:text-gray-400">
                            <i class="fa-solid fa-calendar-day mr-1 text-indigo-500"></i> Fecha de Cierre:
                        </label>
                        <input
                            id="close-date"
                            v-model="selectedDate"
                            type="date"
                            @change="onDateChange"
                            class="rounded-xl bg-gray-50 dark:bg-gray-700 border border-gray-200 dark:border-gray-600 px-4 py-2 text-sm font-bold text-gray-800 dark:text-white focus:ring-2 focus:ring-indigo-500 outline-none"
                        />
                        <button
                            type="button"
                            @click="goToday"
                            class="px-3.5 py-2 rounded-xl bg-indigo-50 dark:bg-indigo-900/30 text-indigo-600 dark:text-indigo-300 text-xs font-bold hover:bg-indigo-100 dark:hover:bg-indigo-900/50 transition-colors"
                        >
                            Hoy
                        </button>
                        <span v-if="loadingDate" class="text-xs font-semibold text-indigo-500 flex items-center gap-1.5">
                            <i class="fa-solid fa-circle-notch fa-spin"></i> Actualizando...
                        </span>
                    </div>
                    <div class="text-xs font-bold text-gray-500 dark:text-gray-400">
                        Mostrando cierre del <span class="text-gray-900 dark:text-white font-black">{{ date }}</span>
                    </div>
                </div>

                <!-- KPI Summary Grid -->
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                    <div class="bg-gradient-to-br from-emerald-600 to-teal-700 text-white p-5 rounded-2xl shadow-lg">
                        <p class="text-[10px] font-black uppercase tracking-widest opacity-80">Total Facturado (Bs.)</p>
                        <p class="text-2xl font-black mt-1 font-mono">Bs. {{ formatBs(summary?.total_bs) }}</p>
                        <p class="text-xs font-semibold opacity-90 mt-1">
                            Equiv. ${{ formatUsd(summary?.total_usd) }} USD
                        </p>
                    </div>

                    <div class="bg-white dark:bg-gray-800 p-5 rounded-2xl border border-gray-100 dark:border-gray-700 shadow-sm">
                        <p class="text-[10px] font-black uppercase tracking-widest text-gray-400">Base Imponible (B.I.G.)</p>
                        <p class="text-2xl font-black text-indigo-600 dark:text-indigo-400 mt-1 font-mono">
                            Bs. {{ formatBs(summary?.big_bs) }}
                        </p>
                        <p class="text-xs font-semibold text-gray-500 dark:text-gray-400 mt-1">
                            IVA (16%): Bs. {{ formatBs(summary?.iva_bs) }}
                        </p>
                    </div>

                    <div class="bg-white dark:bg-gray-800 p-5 rounded-2xl border border-gray-100 dark:border-gray-700 shadow-sm">
                        <p class="text-[10px] font-black uppercase tracking-widest text-gray-400">Facturas del Día</p>
                        <p class="text-2xl font-black text-gray-900 dark:text-white mt-1">
                            {{ summary?.active_count || 0 }} <span class="text-sm font-bold text-emerald-500">Activas</span>
                        </p>
                        <p class="text-xs font-semibold text-rose-500 mt-1">
                            {{ summary?.annulled_count || 0 }} Anuladas · {{ summary?.reverse_count || 0 }} Notas de Crédito
                        </p>
                    </div>

                    <div class="bg-white dark:bg-gray-800 p-5 rounded-2xl border border-gray-100 dark:border-gray-700 shadow-sm">
                        <p class="text-[10px] font-black uppercase tracking-widest text-gray-400">Pagos Registrados</p>
                        <p class="text-lg font-black text-emerald-600 dark:text-emerald-400 mt-1 font-mono">
                            $ {{ formatUsd(summary?.paid_usd) }}
                        </p>
                        <p class="text-xs font-semibold text-gray-500 dark:text-gray-400 mt-1 font-mono">
                            Bs. {{ formatBs(summary?.paid_bs) }}
                        </p>
                    </div>
                </div>

                <!-- Category Breakdown -->
                <div class="bg-white dark:bg-gray-800 rounded-2xl shadow-sm border border-gray-100 dark:border-gray-700 overflow-hidden">
                    <div class="px-6 py-4 border-b border-gray-100 dark:border-gray-700 flex items-center justify-between">
                        <h3 class="font-bold text-sm uppercase tracking-wider text-gray-700 dark:text-gray-200 flex items-center gap-2">
                            <i class="fa-solid fa-layer-group text-indigo-500"></i> Desglose por Categoría (Solo Activas)
                        </h3>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 divide-y sm:divide-y-0 sm:divide-x divide-gray-100 dark:divide-gray-700">
                        <div v-for="cat in categories" :key="cat.label" class="p-5">
                            <div class="flex items-center justify-between">
                                <span class="text-xs font-bold text-gray-500 dark:text-gray-400 uppercase">{{ cat.label }}</span>
                                <span class="px-2.5 py-0.5 rounded-full text-xs font-black bg-indigo-50 dark:bg-indigo-900/40 text-indigo-600 dark:text-indigo-300">
                                    {{ cat.count }}
                                </span>
                            </div>
                            <p class="text-base font-black text-gray-900 dark:text-white mt-2 font-mono">
                                Bs. {{ formatBs(cat.total_bs) }}
                            </p>
                            <p class="text-xs font-semibold text-emerald-600 dark:text-emerald-400 font-mono">
                                ${{ formatUsd(cat.total_usd) }} USD
                            </p>
                        </div>
                    </div>
                </div>

                <!-- Invoices Table -->
                <div class="bg-white dark:bg-gray-800 rounded-2xl shadow-sm border border-gray-100 dark:border-gray-700 overflow-hidden">
                    <div class="px-6 py-4 border-b border-gray-100 dark:border-gray-700">
                        <h3 class="font-bold text-sm uppercase tracking-wider text-gray-700 dark:text-gray-200 flex items-center gap-2">
                            <i class="fa-solid fa-file-invoice-dollar text-indigo-500"></i> Facturas Emitidas el {{ date }} ({{ bills?.length || 0 }})
                        </h3>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-xs">
                            <thead class="bg-gray-50 dark:bg-gray-700/50 text-gray-500 dark:text-gray-300 uppercase text-[10px] font-black">
                                <tr>
                                    <th class="px-4 py-3">N° Factura</th>
                                    <th class="px-4 py-3">Hora</th>
                                    <th class="px-4 py-3">Cliente</th>
                                    <th class="px-4 py-3">Ítem / Categoría</th>
                                    <th class="px-4 py-3 text-right">B.I.G. (Bs)</th>
                                    <th class="px-4 py-3 text-right">IVA (Bs)</th>
                                    <th class="px-4 py-3 text-right">Total (Bs)</th>
                                    <th class="px-4 py-3 text-right">Equiv. USD</th>
                                    <th class="px-4 py-3 text-center">Estado</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                <tr v-for="b in bills" :key="b.id" :class="b.status === 'ANULADA' ? 'opacity-60 bg-rose-50/40 dark:bg-rose-950/10' : 'hover:bg-gray-50 dark:hover:bg-gray-700/30'">
                                    <td class="px-4 py-3 font-mono font-black text-indigo-600 dark:text-indigo-400">
                                        #{{ b.numero_factura || b.id }}
                                    </td>
                                    <td class="px-4 py-3 text-gray-500 dark:text-gray-400">{{ b.hora || '-' }}</td>
                                    <td class="px-4 py-3">
                                        <p class="font-bold text-gray-900 dark:text-white">{{ b.client_name || 'N/A' }}</p>
                                        <p class="text-[10px] text-gray-500">{{ b.client_cedula || '' }}</p>
                                    </td>
                                    <td class="px-4 py-3">
                                        <p class="font-semibold text-gray-800 dark:text-gray-200">{{ b.item_label }}</p>
                                        <span class="text-[10px] uppercase font-bold text-gray-400">{{ b.category }}</span>
                                    </td>
                                    <td class="px-4 py-3 text-right font-mono">{{ formatBs(b.big_bs) }}</td>
                                    <td class="px-4 py-3 text-right font-mono">{{ formatBs(b.iva_bs) }}</td>
                                    <td class="px-4 py-3 text-right font-mono font-bold text-gray-900 dark:text-white">{{ formatBs(b.total_bs) }}</td>
                                    <td class="px-4 py-3 text-right font-mono text-emerald-600 dark:text-emerald-400">${{ formatUsd(b.total_usd) }}</td>
                                    <td class="px-4 py-3 text-center">
                                        <span :class="b.status === 'ANULADA'
                                            ? 'bg-rose-100 text-rose-700 dark:bg-rose-900/40 dark:text-rose-300'
                                            : 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300'"
                                            class="px-2.5 py-0.5 rounded-full text-[10px] font-black uppercase">
                                            {{ b.status }}
                                        </span>
                                    </td>
                                </tr>
                                <tr v-if="!bills || bills.length === 0">
                                    <td colspan="9" class="px-6 py-10 text-center text-gray-400 dark:text-gray-500 font-semibold">
                                        No se registraron facturas para la fecha {{ date }}.
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Reverse Bills / Credit Notes -->
                <div v-if="reverseBills && reverseBills.length > 0" class="bg-white dark:bg-gray-800 rounded-2xl shadow-sm border border-rose-200 dark:border-rose-900/40 overflow-hidden">
                    <div class="px-6 py-4 border-b border-rose-100 dark:border-rose-900/40 bg-rose-50/40 dark:bg-rose-950/20">
                        <h3 class="font-bold text-sm uppercase tracking-wider text-rose-700 dark:text-rose-300 flex items-center gap-2">
                            <i class="fa-solid fa-rotate-left"></i> Notas de Crédito / Anulaciones Registradas ({{ reverseBills.length }})
                        </h3>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-xs">
                            <thead class="bg-gray-50 dark:bg-gray-700/50 text-gray-500 dark:text-gray-300 uppercase text-[10px] font-black">
                                <tr>
                                    <th class="px-4 py-3">N° Nota Crédito</th>
                                    <th class="px-4 py-3">Factura Afectada</th>
                                    <th class="px-4 py-3">N° Control</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                <tr v-for="rb in reverseBills" :key="rb.id">
                                    <td class="px-4 py-3 font-mono font-bold text-rose-600 dark:text-rose-400">{{ rb.numero_nota_credito || '-' }}</td>
                                    <td class="px-4 py-3 font-mono font-bold text-gray-800 dark:text-gray-200">#{{ rb.numero_factura_afect || rb.numero_factura || '-' }}</td>
                                    <td class="px-4 py-3 font-mono text-gray-500">{{ rb.numero_control || '-' }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
