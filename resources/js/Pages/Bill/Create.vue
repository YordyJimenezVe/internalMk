<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import { ref } from 'vue';
const props = defineProps({
  partidas: Object,
  data: Object,
  employee: Object,
  tasa_bcv: Number,
  costo_declarado: [Number, String],
});
const showCedulaModal = ref(false);
const showSerialZoomModal = ref(false);

const formatSerial = (serial, imageUrl = null, tipo = '') => {
    const t = String(tipo || '').toUpperCase();
    if (t.includes('CÁMARA') || t.includes('CAMARA') || t.includes('CULATA')) {
        return 'NO APLICA (CÁMARA)';
    }
    if (t.includes('CAJA')) {
        return 'NO APLICA (CAJA)';
    }
    if (!serial && !imageUrl) return 'NO APARENTA SERIAL';
    if (!serial) return 'VER FOTO ADJUNTA';
    const upper = serial.toUpperCase();
    if (['S/S', 'SIN SERIAL', 'NO APARENTE SERIAL', 'NO APARENTA SERIAL'].includes(upper)) {
        return imageUrl ? 'VER FOTO ADJUNTA' : 'NO APARENTA SERIAL';
    }
    return serial;
};
</script>

<template>
    <AppLayout title="Registro de Facturación">
        <template #header>
            <div class="flex items-center justify-between">
                <h2 class="font-bold text-2xl text-gray-800 dark:text-white leading-tight flex items-center">
                    <i class="fa-solid fa-file-invoice-dollar mr-2 text-indigo-500"></i>Registrar Factura
                </h2>
                <a :href="route('billing')" class="inline-flex items-center px-4 py-2 bg-gray-100 dark:bg-gray-700 hover:bg-gray-200 dark:hover:bg-gray-600 text-gray-700 dark:text-gray-200 text-sm font-bold rounded-xl transition-all">
                    <i class="fa-solid fa-list-check mr-2 text-indigo-500"></i>Ver Historial
                </a>
            </div>
        </template>

        <div class="py-12 bg-gray-50 dark:bg-gray-900 min-h-screen transition-colors duration-300">
            <div class="max-w-5xl mx-auto sm:px-6 lg:px-8">
                <div v-if="$page.props.flash?.error" class="mb-6 p-4 rounded-2xl bg-rose-50 dark:bg-rose-950/40 border border-rose-200 dark:border-rose-800/60 text-rose-700 dark:text-rose-300 flex items-center gap-3 text-sm font-bold shadow-sm">
                    <i class="fa-solid fa-triangle-exclamation text-rose-500 text-lg"></i>
                    <span>{{ $page.props.flash.error }}</span>
                </div>
                <div v-if="$page.props.errors && Object.keys($page.props.errors).length > 0" class="mb-6 p-4 rounded-2xl bg-rose-50 dark:bg-rose-950/40 border border-rose-200 dark:border-rose-800/60 text-rose-700 dark:text-rose-300 text-sm font-bold shadow-sm space-y-1">
                    <div class="flex items-center gap-2"><i class="fa-solid fa-circle-exclamation text-rose-500"></i><span>Revisa los campos obligatorios antes de continuar:</span></div>
                    <ul class="list-disc list-inside text-xs font-semibold pl-2">
                        <li v-for="(msg, field) in $page.props.errors" :key="field">{{ msg }}</li>
                    </ul>
                </div>

                <!-- Overlay de bloqueo durante el guardado para evitar múltiples clics en hosting lento -->
                <div v-if="isSubmitting" class="fixed inset-0 z-[240] bg-gray-900/65 backdrop-blur-sm flex items-center justify-center p-4" role="status" aria-live="assertive">
                    <div class="bg-white dark:bg-gray-800 rounded-3xl p-8 max-w-sm w-full text-center shadow-2xl border border-indigo-100 dark:border-gray-700">
                        <i class="fa-solid fa-circle-notch fa-spin text-4xl text-indigo-500 mb-4"></i>
                        <h3 class="text-lg font-black text-gray-800 dark:text-white uppercase tracking-tight">Procesando Factura...</h3>
                        <p class="text-xs text-gray-500 dark:text-gray-400 mt-2 font-medium">
                            Guardando el registro en el servidor. Por favor no cierres ni recargues esta ventana para evitar duplicados.
                        </p>
                    </div>
                </div>
                <div class="bg-white dark:bg-gray-800 overflow-hidden shadow-2xl rounded-3xl border border-gray-100 dark:border-gray-700/50 p-8">
                    <form ref="form" @submit.prevent="submitForm" class="space-y-8">
                        
                        <!-- Metadata and Inventory Section -->
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-8 pb-8 border-b border-gray-100 dark:border-gray-700">
                            <div class="space-y-6">
                                <h3 class="font-black text-xs uppercase tracking-[0.2em] text-gray-400 dark:text-gray-500 mb-4 flex items-center">
                                    <i class="fa-solid fa-clock mr-2"></i>Fecha y Hora
                                </h3>
                                <div class="grid grid-cols-2 gap-4">
                                    <div>
                                        <label class="block text-[10px] font-bold text-gray-400 dark:text-gray-500 uppercase mb-1 ml-1" for="fecha">Fecha</label>
                                        <input class="appearance-none block w-full bg-gray-50 dark:bg-gray-900 text-gray-700 dark:text-white border border-gray-100 dark:border-gray-700 rounded-xl py-3 px-4 leading-tight focus:outline-none focus:ring-2 focus:ring-indigo-500 transition-all font-semibold text-sm" name="fecha" type="date" v-model="fecha" required>
                                    </div>
                                    <div>
                                        <label class="block text-[10px] font-bold text-gray-400 dark:text-gray-500 uppercase mb-1 ml-1" for="hora">Hora</label>
                                        <input class="appearance-none block w-full bg-gray-50 dark:bg-gray-900 text-gray-700 dark:text-white border border-gray-100 dark:border-gray-700 rounded-xl py-3 px-4 leading-tight focus:outline-none focus:ring-2 focus:ring-indigo-500 transition-all font-semibold text-sm" name="hora" type="time" v-model="hora" required>
                                    </div>
                                </div>
                            </div>

                            <div class="space-y-6">
                                <h3 class="font-black text-xs uppercase tracking-[0.2em] text-gray-400 dark:text-gray-500 mb-4 flex items-center">
                                    <i class="fa-solid fa-box-open mr-2 text-indigo-500"></i>Ítem de Inventario
                                </h3>
                                <div>
                                    <label class="block text-[10px] font-bold text-gray-400 dark:text-gray-500 uppercase mb-1 ml-1" for="partida_id">Referencia de Producto</label>
                                    <div class="relative">
                                        <div class="absolute inset-y-0 left-0 pl-4 flex items-center pointer-events-none">
                                            <i class="fa-solid fa-barcode text-indigo-400"></i>
                                        </div>
                                        <select disabled class="appearance-none block w-full bg-indigo-50/50 dark:bg-indigo-900/20 text-indigo-700 dark:text-indigo-300 border border-indigo-100 dark:border-indigo-800 rounded-xl py-3 pl-11 pr-4 leading-tight font-black uppercase text-sm" id="partida_id" v-model="partida" required>
                                            <option :key="data.id" :value="data.id">{{ (data.tipo && (data.tipo.toUpperCase().includes('MOTOR') || data.tipo.toUpperCase().includes('CAJA')) && observaciones) ? observaciones : data.tipo }} - {{data.marca}} {{data.modelo}} ({{data.codInv}})</option>
                                        </select>
                                    </div>
                                    <input type="hidden" name="partida_id" :value="data.id">
                                </div>
                                <div class="mt-3 p-3.5 bg-gray-50 dark:bg-gray-900/50 rounded-xl border border-gray-100 dark:border-gray-700/60 flex items-center justify-between">
                                    <span class="text-[10px] font-black text-gray-400 dark:text-gray-500 uppercase tracking-widest flex items-center gap-1.5">
                                        <i class="fa-solid fa-folder-closed text-indigo-500"></i> Expediente del Contenedor
                                    </span>
                                    <div class="flex items-center gap-2">
                                        <span class="text-xs font-black text-gray-800 dark:text-white uppercase">
                                            {{ data.container?.expediente || data.expediente || 'N/A' }}
                                        </span>
                                        <span v-if="data.container?.cod" class="px-2 py-0.5 rounded-md bg-indigo-50 dark:bg-indigo-900/40 text-indigo-600 dark:text-indigo-300 font-bold text-[10px] border border-indigo-100 dark:border-indigo-800/30">
                                            {{ data.container.cod }}
                                        </span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Financial Calculations Section -->
                        <div class="space-y-6">
                            <h3 class="font-black text-xs uppercase tracking-[0.2em] text-gray-400 dark:text-gray-500 mb-4 flex items-center">
                                <i class="fa-solid fa-calculator mr-2 text-emerald-500"></i>Detalles Financieros
                            </h3>
                            
                            <div class="grid grid-cols-1 md:grid-cols-4 gap-6">
                                <!-- Producto Divisas -->
                                <div class="p-4 bg-gray-50 dark:bg-gray-900/50 rounded-2xl border border-gray-100 dark:border-gray-700/50 space-y-2">
                                    <label class="text-[10px] font-black text-gray-400 dark:text-gray-500 uppercase tracking-widest flex items-center gap-1">
                                        <i class="fa-solid fa-tag"></i> Precio Divisa
                                    </label>
                                    <input class="w-full bg-transparent text-gray-900 dark:text-white text-xl font-black border-none focus:ring-0 p-0" name="priceDivisa" type="text" v-model="priceDivisa" readonly required>
                                </div>

                                <!-- Valor Tasa -->
                                <div class="p-4 bg-gray-50 dark:bg-gray-900/50 rounded-2xl border border-gray-100 dark:border-gray-700/50 space-y-2">
                                    <label class="text-[10px] font-black text-gray-400 dark:text-gray-500 uppercase tracking-widest flex items-center gap-1">
                                        <i class="fa-solid fa-earth-americas"></i> Tasa BCV
                                    </label>
                                    <input class="w-full bg-transparent text-emerald-600 dark:text-emerald-400 text-xl font-black border-none focus:ring-0 p-0" name="value_divisa" type="text" v-model="valueDivisa" placeholder="0.00" required>
                                </div>

                                <!-- Big (Base) -->
                                <div class="p-4 bg-gray-50 dark:bg-gray-900/50 rounded-2xl border border-gray-100 dark:border-gray-700/50 space-y-2">
                                    <label class="text-[10px] font-black text-gray-400 dark:text-gray-500 uppercase tracking-widest flex items-center gap-1">
                                        <i class="fa-solid fa-coins"></i> Base Imponible
                                    </label>
                                    <input class="w-full bg-transparent text-gray-900 dark:text-white text-xl font-black border-none focus:ring-0 p-0" name="big" type="text" v-model="big" readonly required>
                                </div>

                                <!-- Iva -->
                                <div class="p-4 bg-gray-50 dark:bg-gray-900/50 rounded-2xl border border-gray-100 dark:border-gray-700/50 space-y-2">
                                    <label class="text-[10px] font-black text-gray-400 dark:text-gray-500 uppercase tracking-widest flex items-center gap-1">
                                        <i class="fa-solid fa-percent"></i> IVA (16%)
                                    </label>
                                    <input class="w-full bg-transparent text-rose-500 text-xl font-black border-none focus:ring-0 p-0" name="iva" type="text" v-model="iva" readonly required>
                                </div>
                            </div>

                            <!-- Payment Breakdown -->
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-8 p-8 bg-indigo-50/30 dark:bg-indigo-900/10 rounded-[2.5rem] border border-indigo-100/50 dark:border-indigo-500/10">
                                <!-- Pago Bs -->
                                <div>
                                    <label class="block text-xs font-black text-indigo-700 dark:text-indigo-400 uppercase tracking-widest mb-3" for="bs">
                                        <i class="fa-solid fa-wallet mr-1"></i>Pago en Bs
                                    </label>
                                    <div class="relative">
                                        <span class="absolute left-4 top-1/2 -translate-y-1/2 text-indigo-400 font-bold">Bs.</span>
                                        <input class="appearance-none block w-full bg-white dark:bg-gray-800 text-gray-900 dark:text-white border border-indigo-100 dark:border-indigo-800 rounded-2xl py-4 pl-12 pr-4 leading-tight focus:outline-none focus:ring-4 focus:ring-indigo-500/10 transition-all text-xl font-black" name="bs" type="text" placeholder="0,00" v-model="bsAmount">
                                    </div>
                                </div>

                                <!-- Pago Divisas -->
                                <div>
                                    <label class="block text-xs font-black text-indigo-700 dark:text-indigo-400 uppercase tracking-widest mb-3" for="divisa">
                                        <i class="fa-solid fa-dollar-sign mr-1"></i>Pago en Divisas
                                    </label>
                                    <div class="relative">
                                        <span class="absolute left-4 top-1/2 -translate-y-1/2 text-indigo-400 font-bold">$</span>
                                        <input class="appearance-none block w-full bg-white dark:bg-gray-800 text-gray-900 dark:text-white border border-indigo-100 dark:border-indigo-800 rounded-2xl py-4 pl-8 pr-4 leading-tight focus:outline-none focus:ring-4 focus:ring-indigo-500/10 transition-all text-xl font-black" name="divisa" type="text" v-model="pagoDivisa" placeholder="0,00" required>
                                    </div>
                                </div>

                                <input type="hidden" name="igtf" value="0,00">
                            </div>
                            
                            <!-- Totals Banner -->
                            <div class="pt-4">
                                <div class="bg-gradient-to-br from-indigo-500 to-purple-600 p-8 rounded-[2rem] text-white shadow-xl shadow-indigo-500/20">
                                    <span class="text-[10px] font-black uppercase tracking-[0.3em] opacity-80">Monto Total Facturado</span>
                                    <div class="text-4xl font-black mt-2 flex items-baseline gap-2">
                                        {{ totalAmount }} <span class="text-lg opacity-80">Bs</span>
                                    </div>
                                    <div v-if="totalAmountUsd" class="text-sm font-black text-indigo-100 mt-1 flex items-center gap-1 opacity-90">
                                        <i class="fa-solid fa-dollar-sign text-xs"></i>
                                        <span>{{ totalAmountUsd }} USD</span>
                                    </div>
                                    <input type="hidden" name="precio_total" v-model="totalAmount">
                                    <input type="hidden" name="monto_cancelado" v-model="totalAmount">
                                </div>
                            </div>
                        </div>

                        <!-- Client and Logistics Section -->
                        <div class="space-y-6 pt-8 border-t border-gray-100 dark:border-gray-700">
                             <h3 class="font-black text-xs uppercase tracking-[0.2em] text-gray-400 dark:text-gray-500 mb-4 flex items-center">
                                <i class="fa-solid fa-user-tag mr-2 text-indigo-500"></i>Información del Cliente y Control
                            </h3>
                            
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-8">
                                <div class="space-y-4">
                                    <div v-if="data.tipo && (data.tipo.toUpperCase().includes('MOTOR') || data.tipo.toUpperCase().includes('CAJA') || data.tipo.toUpperCase().includes('CÁMARA') || data.tipo.toUpperCase().includes('CAMARA') || data.tipo.toUpperCase().includes('CULATA'))">
                                        <label class="block text-[10px] font-bold text-gray-400 dark:text-gray-500 uppercase mb-2 ml-1" for="observaciones">
                                            {{ (data.tipo.toUpperCase().includes('CÁMARA') || data.tipo.toUpperCase().includes('CAMARA') || data.tipo.toUpperCase().includes('CULATA')) ? 'Detalle y Lado de Despacho (Cámara)' : 'Detalles de Despacho (Cómo sale)' }}
                                        </label>
                                        <select class="block w-full bg-gray-50 dark:bg-gray-900 text-gray-700 dark:text-white border border-gray-100 dark:border-gray-700 rounded-xl py-3 px-4 focus:ring-2 focus:ring-indigo-500 transition-all font-bold text-sm" v-model="observaciones" name="observaciones" required>
                                            <option value="" disabled>SELECCIONE UNA OPCION</option>
                                            <template v-if="data.tipo.toUpperCase().includes('MOTOR')">
                                                <option value="MOTOR COMPLETO">MOTOR COMPLETO</option>
                                                <option value="MOTOR 7/8">MOTOR 7/8</option>
                                                <option value="MOTOR 3/4">MOTOR 3/4</option>
                                            </template>
                                            <template v-else-if="data.tipo.toUpperCase().includes('CAJA')">
                                                <option value="CAJA COMPLETA">CAJA COMPLETA</option>
                                                <option value="CAJA SIN TURBINA">CAJA SIN TURBINA</option>
                                            </template>
                                            <template v-else-if="data.tipo.toUpperCase().includes('CÁMARA') || data.tipo.toUpperCase().includes('CAMARA') || data.tipo.toUpperCase().includes('CULATA')">
                                                <option value="CÁMARA COMPLETA - LADO DERECHO (R)">CÁMARA COMPLETA - LADO DERECHO (R)</option>
                                                <option value="CÁMARA COMPLETA - LADO IZQUIERDO (L)">CÁMARA COMPLETA - LADO IZQUIERDO (L)</option>
                                                <option value="SOLO CAPARAZÓN - LADO DERECHO (R)">SOLO CAPARAZÓN - LADO DERECHO (R)</option>
                                                <option value="SOLO CAPARAZÓN - LADO IZQUIERDO (L)">SOLO CAPARAZÓN - LADO IZQUIERDO (L)</option>
                                                <option value="CÁMARA COMPLETA">CÁMARA COMPLETA (UN SOLO LADO)</option>
                                                <option value="SOLO CAPARAZÓN">SOLO CAPARAZÓN (UN SOLO LADO)</option>
                                                <option v-if="observaciones && !['CÁMARA COMPLETA - LADO IZQUIERDO (L)', 'CÁMARA COMPLETA - LADO DERECHO (R)', 'SOLO CAPARAZÓN - LADO IZQUIERDO (L)', 'SOLO CAPARAZÓN - LADO DERECHO (R)', 'CÁMARA COMPLETA', 'SOLO CAPARAZÓN'].includes(observaciones)" :value="observaciones">
                                                    {{ observaciones }}
                                                </option>
                                            </template>
                                        </select>
                                    </div>
                                    <div v-if="isWarrantyEligible" class="p-4 bg-amber-50/60 dark:bg-amber-950/20 rounded-2xl border border-amber-200/70 dark:border-amber-800/40 space-y-2">
                                        <div class="flex items-center justify-between gap-2">
                                            <label class="block text-[10px] font-black text-amber-700 dark:text-amber-400 uppercase tracking-wider ml-1" for="warranty_months">
                                                <i class="fa-solid fa-shield-halved mr-1"></i>Vencimiento de Póliza de Garantía (Máx. 4 meses)
                                            </label>
                                            <span v-if="warrantyExpiryPreview" class="text-[10px] font-black text-rose-600 dark:text-rose-400 bg-white/80 dark:bg-gray-900/70 px-2 py-0.5 rounded-lg border border-amber-200/60 dark:border-amber-800/40">
                                                Vence: {{ warrantyExpiryPreview }}
                                            </span>
                                        </div>
                                        <select
                                            id="warranty_months"
                                            name="warranty_months"
                                            v-model.number="warrantyMonths"
                                            class="block w-full bg-white dark:bg-gray-900 text-gray-800 dark:text-white border border-amber-200 dark:border-amber-800 rounded-xl py-3 px-4 focus:ring-2 focus:ring-amber-500 transition-all font-bold text-sm"
                                        >
                                            <option :value="1">1 mes (30 días)</option>
                                            <option :value="2">2 meses (60 días)</option>
                                            <option :value="3">3 meses (90 días)</option>
                                            <option :value="4">4 meses (120 días)</option>
                                        </select>
                                    </div>
                                    <div class="relative grid grid-cols-1 lg:grid-cols-2 gap-4">
                                        <div>
                                            <label class="block text-[10px] font-bold text-gray-400 dark:text-gray-500 uppercase mb-2 ml-1" for="client_name">Nombre de Cliente</label>
                                            <input class="appearance-none block w-full bg-gray-50 dark:bg-gray-900 text-gray-700 dark:text-white border border-gray-100 dark:border-gray-700 rounded-xl py-3 px-4 focus:ring-2 focus:ring-indigo-500 transition-all font-bold" name="client_name" type="text" v-model="clientName" @input="lookupClients(clientName)" @blur="hideClientSuggestions" autocomplete="off" placeholder="EJ: JUAN PÉREZ" required>
                                        </div>
                                        <div>
                                            <label class="block text-[10px] font-bold text-gray-400 dark:text-gray-500 uppercase mb-2 ml-1" for="client_cedula">Cédula / RIF</label>
                                            <input class="appearance-none block w-full bg-gray-50 dark:bg-gray-900 text-gray-700 dark:text-white border border-gray-100 dark:border-gray-700 rounded-xl py-3 px-4 focus:ring-2 focus:ring-indigo-500 transition-all font-bold" name="client_cedula" type="text" v-model="clientCedula" @input="lookupClients(clientCedula)" @blur="hideClientSuggestions" autocomplete="off" placeholder="EJ: V-12345678">
                                        </div>
                                        <div
                                            v-if="showClientSuggestions && clientSuggestions.length > 0"
                                            class="absolute left-0 right-0 top-full mt-1 z-30 bg-white dark:bg-gray-800 border border-indigo-200 dark:border-indigo-700 rounded-2xl shadow-2xl overflow-hidden max-h-56 overflow-y-auto"
                                        >
                                            <div class="px-3.5 py-1.5 bg-indigo-50 dark:bg-indigo-950/60 text-[10px] font-black uppercase tracking-wider text-indigo-600 dark:text-indigo-300">
                                                Clientes frecuentes encontrados
                                            </div>
                                            <button
                                                v-for="(client, idx) in clientSuggestions"
                                                :key="idx"
                                                type="button"
                                                @mousedown.prevent="applyClientSuggestion(client)"
                                                class="w-full text-left px-3.5 py-2.5 hover:bg-indigo-50 dark:hover:bg-indigo-900/30 transition-colors border-t border-gray-100 dark:border-gray-700 flex items-center justify-between gap-2"
                                            >
                                                <div class="min-w-0">
                                                    <p class="text-xs font-bold text-gray-900 dark:text-white truncate">{{ client.client_name }}</p>
                                                    <p class="text-[11px] text-gray-500 dark:text-gray-400 truncate">
                                                        {{ client.client_cedula }} {{ client.client_phone ? '· ' + client.client_phone : '' }}
                                                    </p>
                                                </div>
                                                <span class="shrink-0 text-[10px] px-2 py-0.5 rounded-full bg-indigo-100 dark:bg-indigo-900/50 text-indigo-700 dark:text-indigo-300 font-bold">
                                                    {{ client.purchases }}x
                                                </span>
                                            </button>
                                        </div>
                                    </div>
                                    <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                                        <div>
                                            <label class="block text-[10px] font-bold text-gray-400 dark:text-gray-500 uppercase mb-2 ml-1" for="client_phone">Teléfono</label>
                                            <input class="appearance-none block w-full bg-gray-50 dark:bg-gray-900 text-gray-700 dark:text-white border border-gray-100 dark:border-gray-700 rounded-xl py-3 px-4 focus:ring-2 focus:ring-indigo-500 transition-all font-bold" name="client_phone" type="text" v-model="clientPhone" placeholder="EJ: 0412-1234567">
                                        </div>
                                        <div>
                                            <label class="block text-[10px] font-bold text-gray-400 dark:text-gray-500 uppercase mb-2 ml-1" for="client_email">Correo Electrónico</label>
                                            <input class="appearance-none block w-full bg-gray-50 dark:bg-gray-900 text-gray-700 dark:text-white border border-gray-100 dark:border-gray-700 rounded-xl py-3 px-4 focus:ring-2 focus:ring-indigo-500 transition-all font-bold" name="client_email" type="email" v-model="clientEmail" placeholder="EJ: CLIENTE@CORREO.COM">
                                        </div>
                                    </div>
                                    <div>
                                        <label class="block text-[10px] font-bold text-gray-400 dark:text-gray-500 uppercase mb-2 ml-1" for="client_address">Dirección</label>
                                        <input class="appearance-none block w-full bg-gray-50 dark:bg-gray-900 text-gray-700 dark:text-white border border-gray-100 dark:border-gray-700 rounded-xl py-3 px-4 focus:ring-2 focus:ring-indigo-500 transition-all font-bold" name="client_address" type="text" v-model="clientAddress" placeholder="Dirección del cliente">
                                    </div>
                                    <div v-if="data.observation" class="p-4 bg-amber-50 dark:bg-amber-900/20 rounded-2xl border border-amber-100 dark:border-amber-900/30">
                                        <label class="block text-[10px] font-black text-amber-800 dark:text-amber-400 uppercase tracking-widest mb-1 flex items-center gap-1">
                                            <i class="fa-solid fa-comment-dots text-amber-500"></i> Observación del Inventario / Asesor
                                        </label>
                                        <p class="text-xs text-amber-700 dark:text-amber-300 font-bold uppercase">{{ data.observation }}</p>
                                    </div>
                                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                        <div class="p-4 bg-indigo-50/50 dark:bg-indigo-900/20 rounded-2xl border border-indigo-100 dark:border-indigo-900/30">
                                            <label class="block text-[10px] font-black text-indigo-700 dark:text-indigo-400 uppercase tracking-widest mb-1 flex items-center gap-1">
                                                <i class="fa-solid fa-barcode text-indigo-500"></i> Serial del Motor
                                            </label>
                                            <p class="text-sm font-black text-indigo-900 dark:text-indigo-300 uppercase">{{ formatSerial(data.serial, data.serial_image_url, data.tipo) }}</p>
                                        </div>
                                        <div class="p-4 bg-indigo-50/50 dark:bg-indigo-900/20 rounded-2xl border border-indigo-100 dark:border-indigo-900/30">
                                            <label class="block text-[10px] font-black text-indigo-700 dark:text-indigo-400 uppercase tracking-widest mb-1 flex items-center gap-1">
                                                <i class="fa-solid fa-folder-closed text-indigo-500"></i> Expediente Contenedor
                                            </label>
                                            <p class="text-sm font-black text-indigo-900 dark:text-indigo-300 uppercase">
                                                {{ data.container?.expediente || data.expediente || 'N/A' }}
                                                <span v-if="data.container?.cod" class="text-xs text-indigo-500 dark:text-indigo-400 font-bold ml-1">({{ data.container.cod }})</span>
                                            </p>
                                        </div>
                                    </div>
                                </div>

                                <div class="space-y-4">
                                    <div class="grid grid-cols-2 gap-4">
                                        <div>
                                            <label class="block text-[10px] font-bold text-gray-400 dark:text-gray-500 uppercase mb-2 ml-1 text-indigo-600 dark:text-indigo-400" for="numero_factura">Nro. de Factura</label>
                                            <input v-model="formData.numero_factura" class="appearance-none block w-full bg-white dark:bg-gray-800 text-indigo-600 dark:text-indigo-400 border border-indigo-200 dark:border-indigo-800 rounded-xl py-3 px-4 shadow-sm focus:ring-2 focus:ring-indigo-500 transition-all font-black text-sm" name="numero_factura" type="text" placeholder="0001" :required="!(formData.numero_control && formData.numero_control.trim())">
                                        </div>
                                        <div>
                                            <label class="block text-[10px] font-bold text-gray-400 dark:text-gray-500 uppercase mb-2 ml-1" for="numero_control">Nro. de Control</label>
                                            <input v-model="formData.numero_control" class="appearance-none block w-full bg-gray-50 dark:bg-gray-900 text-gray-700 dark:text-white border border-gray-100 dark:border-gray-700 rounded-xl py-3 px-4 focus:ring-2 focus:ring-indigo-500 transition-all font-bold text-sm" name="numero_control" type="text" placeholder="CONT-001" :required="!(formData.numero_factura && formData.numero_factura.trim())">
                                        </div>
                                    </div>
                                    <p class="text-[10px] text-gray-400 dark:text-gray-500 font-semibold -mt-2 ml-1">
                                        Indique al menos uno: Nro. de Factura o Nro. de Control.
                                    </p>

                                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                        <!-- Client ID Card Preview -->
                                        <div v-if="data.client_cedula_url" class="p-4 bg-gray-50 dark:bg-gray-900/50 rounded-2xl border border-dashed border-gray-200 dark:border-gray-700 flex flex-col items-center gap-3">
                                            <label class="block w-full text-[10px] font-black text-gray-400 dark:text-gray-500 uppercase tracking-widest text-center">Documento de Identidad</label>
                                            <div @click="showCedulaModal = true" class="relative group cursor-zoom-in w-full max-w-[200px] flex items-center justify-center">
                                                <img :src="data.client_cedula_url" class="rounded-xl shadow-lg border-2 border-white dark:border-gray-800 transition-transform group-hover:scale-[1.02] max-w-full max-h-40 object-contain" alt="Cédula de Identidad">
                                                <div class="absolute inset-0 bg-black/40 opacity-0 group-hover:opacity-100 flex items-center justify-center rounded-xl transition-opacity">
                                                    <i class="fa-solid fa-magnifying-glass-plus text-white text-2xl"></i>
                                                </div>
                                            </div>
                                            <p class="text-[9px] text-gray-400 font-bold uppercase tracking-tighter italic">Ampliar Cédula</p>
                                        </div>

                                        <!-- Serial Image Preview -->
                                        <div v-if="data.serial_image_url" class="p-4 bg-gray-50 dark:bg-gray-900/50 rounded-2xl border border-dashed border-gray-200 dark:border-gray-700 flex flex-col items-center gap-3">
                                            <label class="block w-full text-[10px] font-black text-gray-400 dark:text-gray-500 uppercase tracking-widest text-center">Foto del Serial</label>
                                            <div @click="showSerialZoomModal = true" class="relative group cursor-zoom-in w-full max-w-[200px] flex items-center justify-center">
                                                <img :src="data.serial_image_url" class="rounded-xl shadow-lg border-2 border-white dark:border-gray-800 transition-transform group-hover:scale-[1.02] max-w-full max-h-40 object-contain" alt="Foto del Serial">
                                                <div class="absolute inset-0 bg-black/40 opacity-0 group-hover:opacity-100 flex items-center justify-center rounded-xl transition-opacity">
                                                    <i class="fa-solid fa-magnifying-glass-plus text-white text-2xl"></i>
                                                </div>
                                            </div>
                                            <p class="text-[9px] text-gray-400 font-bold uppercase tracking-tighter italic">Ampliar Serial</p>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Hidden Inputs and Submit -->
                        <div class="pt-10 flex flex-col md:flex-row items-center justify-between gap-6 border-t border-gray-100 dark:border-gray-700">
                            <div class="flex items-center gap-2 text-gray-400 dark:text-gray-500 text-xs">
                                <i class="fa-solid fa-shield-halved"></i>
                                <span>Verifique todos los montos antes de proceder</span>
                            </div>
                            
                            <input type="hidden" v-model="pagoDivisaHidden">
                            <input type="hidden" v-model="pagoBsHidden">
                            <input type="hidden" name="billing_request_id" :value="data.billing_request_id">
                            <input type="hidden" name="idempotency_key" :value="idempotencyKey">
                            
                            <button
                                type="submit"
                                :disabled="isSubmitting"
                                class="w-full md:w-auto bg-indigo-600 hover:bg-indigo-700 text-white font-black py-4 px-12 rounded-[2rem] shadow-2xl shadow-indigo-600/30 transition-all transform hover:scale-[1.03] active:scale-95 flex items-center justify-center gap-3 disabled:opacity-60 disabled:cursor-not-allowed disabled:transform-none"
                            >
                                <i v-if="isSubmitting" class="fa-solid fa-circle-notch fa-spin text-xl"></i>
                                <i v-else class="fa-solid fa-floppy-disk text-xl"></i>
                                {{ isSubmitting ? 'PROCESANDO FACTURA...' : 'PROCESAR FACTURACIÓN' }}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <!-- ID Card Modal -->
        <div v-if="showCedulaModal" class="fixed inset-0 z-[200] flex items-center justify-center p-4 sm:p-10">
            <div class="fixed inset-0 bg-gray-950/90 backdrop-blur-md transition-opacity" @click="showCedulaModal = false"></div>
            
            <div class="relative max-w-5xl w-full animate-in zoom-in-95 duration-300">
                <button @click="showCedulaModal = false" class="absolute -top-16 right-0 text-white/70 hover:text-white transition-colors flex items-center gap-2 font-black uppercase tracking-widest text-xs">
                    <span>Cerrar</span>
                    <i class="fa-solid fa-circle-xmark text-3xl"></i>
                </button>
                
                <div class="bg-white dark:bg-gray-900 p-3 rounded-[2.5rem] shadow-2xl border-4 border-white/10 overflow-hidden">
                    <img :src="data.client_cedula_url" class="w-full h-auto rounded-[2rem] shadow-inner" alt="Cédula Ampliada">
                </div>
            </div>
        </div>

        <!-- Serial Zoom Modal -->
        <div v-if="showSerialZoomModal" class="fixed inset-0 z-[200] flex items-center justify-center p-4 sm:p-10">
            <div class="fixed inset-0 bg-gray-950/90 backdrop-blur-md transition-opacity" @click="showSerialZoomModal = false"></div>
            
            <div class="relative max-w-5xl w-full animate-in zoom-in-95 duration-300">
                <button @click="showSerialZoomModal = false" class="absolute -top-16 right-0 text-white/70 hover:text-white transition-colors flex items-center gap-2 font-black uppercase tracking-widest text-xs">
                    <span>Cerrar</span>
                    <i class="fa-solid fa-circle-xmark text-3xl"></i>
                </button>
                
                <div class="bg-white dark:bg-gray-900 p-3 rounded-[2.5rem] shadow-2xl border-4 border-white/10 overflow-hidden">
                    <img :src="data.serial_image_url" class="w-full h-auto rounded-[2rem] shadow-inner" alt="Serial Ampliado">
                </div>
            </div>
        </div>
    </AppLayout>
</template>
<script>
export default {
    data() {
        return {
            isSubmitting: false,
            idempotencyKey: '',
            formatValue: '',
            bsAmount:'',
            priceDivisa:'',
            pagoDivisaHidden:'',
            pagoBsHidden:'',
            valueDivisa:'',
            pagoDivisa: '',
            montoCancelado:'',
            igtf: '',
            iva: '',
            partida:'',
            big: '',
            totalAmount: '',
            totalAmountUsd: '',
            clientName: '',
            clientCedula: '',
            clientPhone: '',
            clientAddress: '',
            clientEmail: '',
            clientSuggestions: [],
            showClientSuggestions: false,
            clientLookupTimer: null,
            fecha: '',
            hora: '',
            observaciones: '',
            warrantyMonths: 3,
            formData: {
                partida: {
                    value: '0',
                    label: 'seleccione'
                },
                big: '',
                igtf: '',
                iva: '',
                numero_factura: '',
                numero_control: '',
                precio_total: '',
                // numero_nota_credito: '',
                // numero_factura_afect: '',
            },
        };
    },
    computed: {
        isWarrantyEligible() {
            const raw = String(this.data?.tipo || '')
                .normalize('NFD')
                .replace(/[\u0300-\u036f]/g, '')
                .toUpperCase();
            return Boolean(
                this.data?.is_motor ||
                this.data?.is_caja ||
                this.data?.is_camara ||
                raw.includes('MOTOR') ||
                raw.includes('CAJA') ||
                raw.includes('TRANSMIS') ||
                raw.includes('CAMARA') ||
                raw.includes('CULATA')
            );
        },
        warrantyExpiryPreview() {
            if (!this.fecha) return '';
            const months = Math.min(4, Math.max(1, parseInt(this.warrantyMonths, 10) || 1));
            const parts = String(this.fecha).substring(0, 10).split('-').map(Number);
            if (parts.length !== 3 || parts.some(isNaN)) return '';
            const dt = new Date(parts[0], parts[1] - 1, parts[2]);
            dt.setDate(dt.getDate() + months * 30);
            const dd = String(dt.getDate()).padStart(2, '0');
            const mm = String(dt.getMonth() + 1).padStart(2, '0');
            const yyyy = dt.getFullYear();
            return `${dd}/${mm}/${yyyy}`;
        },
    },
    watch: {
        bsAmount(newValue){
            this.bsAmount=this.thousandsSeparator(newValue)
        },
        pagoDivisa(newValue) {
            this.calculatePaymentDetails();
        },
        valueDivisa(newValue) {
            this.calculateInvoiceDetails();
        }
    },
    mounted() {
        // Conservar 4 decimales oficiales de la tasa BCV para evitar deriva de redondeo
        this.valueDivisa = parseFloat(this.tasa_bcv || 0).toFixed(4);

        // PRECIO DIVISA (Base Imponible en USD con utilidad ya cargada)
        let declaredUSD = parseFloat(this.$page.props.costo_declarado || 0);
        if (declaredUSD <= 0) {
            let costoUsd = parseFloat(this.data.costo || 0);
            const rateFloat = parseFloat(this.valueDivisa) || 0;
            if (costoUsd <= 0 && parseFloat(this.data.costo_importacion_unitario || 0) > 0 && rateFloat > 0) {
                costoUsd = parseFloat(this.data.costo_importacion_unitario) / rateFloat;
            }
            declaredUSD = costoUsd;
        }
        this.priceDivisa = declaredUSD > 0 ? declaredUSD.toFixed(2) : '0.00';

        const initialUSD = this.data.price_sale || this.$page.props.costo_declarado || this.priceDivisa;
        this.pagoDivisa = parseFloat(initialUSD).toFixed(2);

        // Realizar todos los cálculos a la TASA BCV DEL DÍA DE HOY
        this.calculateInvoiceDetails();

        this.clientName = this.data['client_name'] || '';
        this.clientCedula = this.data['client_cedula'] || '';
        this.clientPhone = this.data['client_phone'] || '';
        this.clientAddress = this.data['client_address'] || '';
        this.clientEmail = this.data['client_email'] || '';
        this.partida = this.data.id;
        const tipoUpper = (this.data.tipo || '').toUpperCase();
        const obsUpper = (this.data['observation'] || '').trim().toUpperCase();
        const isCamaraItem = tipoUpper.includes('CÁMARA') || tipoUpper.includes('CAMARA') || tipoUpper.includes('CULATA');
        const isCajaItem = tipoUpper.includes('CAJA') || tipoUpper.includes('TRANSMIS');
        this.warrantyMonths = isCamaraItem ? 1 : (isCajaItem ? 2 : 3);

        const validOptions = ['MOTOR COMPLETO', 'MOTOR 7/8', 'MOTOR 3/4', 'CAJA COMPLETA', 'CAJA SIN TURBINA'];
        const matched = validOptions.find(opt => obsUpper === opt || obsUpper.includes(opt));

        if (isCamaraItem) {
            const validOptions = [
                'CÁMARA COMPLETA - LADO DERECHO (R)',
                'CÁMARA COMPLETA - LADO IZQUIERDO (L)',
                'SOLO CAPARAZÓN - LADO DERECHO (R)',
                'SOLO CAPARAZÓN - LADO IZQUIERDO (L)',
                'CÁMARA COMPLETA',
                'SOLO CAPARAZÓN'
            ];
            if (validOptions.includes(obsUpper)) {
                this.observaciones = obsUpper;
            } else {
                const side = this.data.camera_side || (obsUpper.includes('DERECH') || obsUpper === 'R' ? 'R' : (obsUpper.includes('IZQUIERD') || obsUpper === 'L' ? 'L' : null));
                const isCaparazon = obsUpper.includes('CAPARAZON') || obsUpper.includes('CAPARAZÓN');
                if (side === 'R') {
                    this.observaciones = isCaparazon ? 'SOLO CAPARAZÓN - LADO DERECHO (R)' : 'CÁMARA COMPLETA - LADO DERECHO (R)';
                } else if (side === 'L') {
                    this.observaciones = isCaparazon ? 'SOLO CAPARAZÓN - LADO IZQUIERDO (L)' : 'CÁMARA COMPLETA - LADO IZQUIERDO (L)';
                } else {
                    this.observaciones = isCaparazon ? 'SOLO CAPARAZÓN' : 'CÁMARA COMPLETA';
                }
            }
        } else if (isCajaItem) {
            this.observaciones = obsUpper.includes('SIN TURBINA') ? 'CAJA SIN TURBINA' : 'CAJA COMPLETA';
        } else if (matched) {
            this.observaciones = matched;
        } else if (obsUpper.includes('COMPLETO')) {
            this.observaciones = 'MOTOR COMPLETO';
        } else if (obsUpper.includes('7/8')) {
            this.observaciones = 'MOTOR 7/8';
        } else if (obsUpper.includes('3/4')) {
            this.observaciones = 'MOTOR 3/4';
        } else if (this.data.tipo && validOptions.some(opt => this.data.tipo.toUpperCase().includes(opt.split(' ')[0]))) {
            this.observaciones = this.data.tipo.toUpperCase();
        } else {
            this.observaciones = this.data.tipo || 'MOTOR 7/8';
        }

        // Set current date and time
        const now = new Date();
        const year = now.getFullYear();
        const month = String(now.getMonth() + 1).padStart(2, '0');
        const day = String(now.getDate()).padStart(2, '0');
        this.fecha = `${year}-${month}-${day}`;
        this.hora = now.toTimeString().split(' ')[0].substring(0, 5);

        // Generar llave única de idempotencia para esta sesión de facturación
        if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
            this.idempotencyKey = `bill-${this.data.id}-${crypto.randomUUID()}`;
        } else {
            this.idempotencyKey = `bill-${this.data.id}-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;
        }
    },
    methods: {
        lookupClients(query) {
            clearTimeout(this.clientLookupTimer);
            const trimmed = String(query || '').trim();
            if (trimmed.length < 2) {
                this.clientSuggestions = [];
                this.showClientSuggestions = false;
                return;
            }
            this.clientLookupTimer = setTimeout(async () => {
                try {
                    const url = typeof route === 'function' ? route('api.clients.lookup') : '/api/clients/lookup';
                    const res = await fetch(`${url}?q=${encodeURIComponent(trimmed)}`, {
                        headers: { Accept: 'application/json' },
                    });
                    if (!res.ok) return;
                    const list = await res.json();
                    this.clientSuggestions = Array.isArray(list) ? list : [];
                    this.showClientSuggestions = this.clientSuggestions.length > 0;
                } catch (e) {
                    this.clientSuggestions = [];
                    this.showClientSuggestions = false;
                }
            }, 250);
        },
        applyClientSuggestion(client) {
            this.clientName = client.client_name || this.clientName;
            this.clientCedula = client.client_cedula || this.clientCedula;
            if (client.client_phone) this.clientPhone = client.client_phone;
            if (client.client_address) this.clientAddress = client.client_address;
            if (client.client_email) this.clientEmail = client.client_email;
            this.showClientSuggestions = false;
            this.clientSuggestions = [];
        },
        hideClientSuggestions() {
            setTimeout(() => {
                this.showClientSuggestions = false;
            }, 180);
        },
        submitForm() {
            if (this.isSubmitting) return;
            this.isSubmitting = true;

            const data = {};
            for (const element of this.$refs.form.elements) {
                if (element.name) {
                    data[element.name] = element.value;
                }
            }
            data.idempotency_key = this.idempotencyKey;

            let succeeded = false;
            this.$inertia.post('/billing/store', data, {
                onSuccess: () => {
                    succeeded = true;
                },
                onError: () => {
                    this.isSubmitting = false;
                },
                onCancel: () => {
                    this.isSubmitting = false;
                },
                onFinish: () => {
                    if (!succeeded) {
                        this.isSubmitting = false;
                    }
                },
            });
        },
        thousandsSeparator(param){
            return param
            .replace(/\D/g, "") // Remover caracteres no numéricos
            .replace(/([0-9])([0-9]{2})$/, "$1,$2") // agregar , luego de 2 digitos
            .replace(/\B(?=(\d{3})+(?!\d)\.?)/g, "."); // Agegar decimal
        },
        normalizeUSD(usdValue) {
            let cleanStr = String(usdValue);
            if (cleanStr.includes(',') && cleanStr.includes('.')) {
                if (cleanStr.indexOf('.') < cleanStr.indexOf(',')) {
                    cleanStr = cleanStr.replace(/\./g, "").replace(",", ".");
                } else {
                    cleanStr = cleanStr.replace(/,/g, "");
                }
            } else if (cleanStr.includes(',')) {
                if (cleanStr.match(/,\d{2}$/)) {
                    cleanStr = cleanStr.replace(/\./g, "").replace(",", ".");
                } else {
                    cleanStr = cleanStr.replace(/,/g, "");
                }
            }
            return parseFloat(cleanStr) || 0;
        },
        calculateInvoiceDetails() {
            if (!this.priceDivisa) return;

            const usdFloat = this.normalizeUSD(this.priceDivisa);
            const rateFloat = this.normalizeUSD(this.valueDivisa);

            // 1. BIG (Base Imponible en Bs, usando precisión completa de la tasa BCV)
            const bigCents = Math.round(usdFloat * rateFloat * 100);
            this.big = this.thousandsSeparator(String(bigCents));

            // 2. IVA (16%)
            const ivaCents = Math.round(bigCents * 0.16);
            this.iva = this.thousandsSeparator(String(ivaCents));

            // 3. Monto Total Facturado (BIG + IVA)
            const generalCents = bigCents + ivaCents;
            this.totalAmount = this.thousandsSeparator(String(generalCents));
            this.totalAmountUsd = (usdFloat * 1.16).toFixed(2);

            // Recalculamos los detalles del pago ya que cambió el total facturado
            this.calculatePaymentDetails();
        },
        calculatePaymentDetails() {
            this.igtf = '0,00';
            this.montoCancelado = this.totalAmount;
        }
    }
};
</script>