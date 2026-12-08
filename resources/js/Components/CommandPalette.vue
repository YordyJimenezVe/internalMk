<script setup>
import { ref, computed, watch, nextTick, onMounted, onUnmounted } from 'vue';
import { router } from '@inertiajs/vue3';
import axios from 'axios';
import { debounce } from '@/utils/debounce';

const props = defineProps({
    open: { type: Boolean, default: false },
});

const emit = defineEmits(['close']);

const query = ref('');
const loading = ref(false);
const results = ref({ items: [], billings: [], containers: [] });
const activeIndex = ref(0);
const inputRef = ref(null);

const flatResults = computed(() => {
    const list = [];
    results.value.items.forEach((r) => list.push({ ...r, group: 'Inventario', icon: 'fa-solid fa-box text-indigo-500' }));
    results.value.billings.forEach((r) => list.push({ ...r, group: 'Facturas', icon: 'fa-solid fa-file-invoice-dollar text-emerald-500' }));
    results.value.containers.forEach((r) => list.push({ ...r, group: 'Contenedores', icon: 'fa-solid fa-cube text-amber-500' }));
    return list;
});

const runSearch = debounce(async (term) => {
    if (!term || term.trim().length < 2) {
        results.value = { items: [], billings: [], containers: [] };
        loading.value = false;
        return;
    }
    loading.value = true;
    try {
        const res = await axios.get(route('api.global_search'), { params: { q: term.trim() } });
        results.value = res.data || { items: [], billings: [], containers: [] };
        activeIndex.value = 0;
    } catch (e) {
        results.value = { items: [], billings: [], containers: [] };
    } finally {
        loading.value = false;
    }
}, 220);

watch(query, (val) => {
    if (val.trim().length >= 2) {
        loading.value = true;
    }
    runSearch(val);
});

watch(() => props.open, async (isOpen) => {
    if (isOpen) {
        query.value = '';
        results.value = { items: [], billings: [], containers: [] };
        activeIndex.value = 0;
        await nextTick();
        inputRef.value?.focus();
    }
});

const selectResult = (entry) => {
    if (!entry?.url) return;
    emit('close');
    if (entry.external) {
        window.open(entry.url, '_blank');
    } else {
        router.visit(entry.url);
    }
};

const onKeydown = (e) => {
    if (!props.open) return;
    if (e.key === 'Escape') {
        e.preventDefault();
        emit('close');
    } else if (e.key === 'ArrowDown') {
        e.preventDefault();
        if (flatResults.value.length > 0) {
            activeIndex.value = (activeIndex.value + 1) % flatResults.value.length;
        }
    } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        if (flatResults.value.length > 0) {
            activeIndex.value = (activeIndex.value - 1 + flatResults.value.length) % flatResults.value.length;
        }
    } else if (e.key === 'Enter' && flatResults.value[activeIndex.value]) {
        e.preventDefault();
        selectResult(flatResults.value[activeIndex.value]);
    }
};

onMounted(() => window.addEventListener('keydown', onKeydown));
onUnmounted(() => window.removeEventListener('keydown', onKeydown));
</script>

<template>
    <div v-if="open" class="fixed inset-0 z-[230] flex items-start justify-center pt-[10vh] px-4" role="dialog" aria-modal="true">
        <div class="fixed inset-0 bg-gray-900/65 backdrop-blur-sm" @click="emit('close')"></div>

        <div class="relative w-full max-w-2xl bg-white dark:bg-gray-800 rounded-2xl shadow-2xl border border-gray-200 dark:border-gray-700 overflow-hidden">
            <!-- Input -->
            <div class="flex items-center px-4 py-3.5 border-b border-gray-100 dark:border-gray-700 gap-3">
                <i class="fa-solid fa-magnifying-glass text-indigo-500 text-base"></i>
                <input
                    ref="inputRef"
                    v-model="query"
                    type="text"
                    placeholder="Buscar motor, serial, código, factura, cliente o contenedor..."
                    class="w-full bg-transparent border-0 focus:ring-0 text-sm sm:text-base font-semibold text-gray-800 dark:text-white placeholder-gray-400"
                />
                <i v-if="loading" class="fa-solid fa-circle-notch fa-spin text-indigo-500 text-sm"></i>
                <kbd class="hidden sm:inline-block px-2 py-0.5 text-[10px] font-bold text-gray-400 bg-gray-100 dark:bg-gray-700 rounded-md">ESC</kbd>
            </div>

            <!-- Results -->
            <div class="max-h-[60vh] overflow-y-auto divide-y divide-gray-100 dark:divide-gray-700/60">
                <div v-if="query.trim().length < 2" class="p-8 text-center text-xs text-gray-400 dark:text-gray-500 font-semibold">
                    Escribe al menos 2 caracteres para buscar en Inventario, Facturas y Contenedores.
                </div>
                <div v-else-if="!loading && flatResults.length === 0" class="p-8 text-center text-sm text-gray-500 dark:text-gray-400 font-semibold">
                    Sin resultados para "{{ query }}".
                </div>
                <button
                    v-for="(entry, idx) in flatResults"
                    :key="`${entry.group}-${entry.id}`"
                    type="button"
                    @click="selectResult(entry)"
                    @mouseenter="activeIndex = idx"
                    :class="[
                        idx === activeIndex ? 'bg-indigo-50 dark:bg-indigo-900/30' : 'hover:bg-gray-50 dark:hover:bg-gray-700/40',
                        'w-full text-left px-4 py-3 flex items-center justify-between gap-3 transition-colors'
                    ]"
                >
                    <div class="flex items-center gap-3 min-w-0">
                        <div class="h-9 w-9 rounded-xl bg-gray-100 dark:bg-gray-700/70 flex items-center justify-center shrink-0">
                            <i :class="entry.icon"></i>
                        </div>
                        <div class="min-w-0">
                            <div class="text-sm font-bold text-gray-800 dark:text-white truncate">{{ entry.title }}</div>
                            <div class="text-xs text-gray-500 dark:text-gray-400 truncate">{{ entry.subtitle }}</div>
                        </div>
                    </div>
                    <div class="flex items-center gap-2 shrink-0">
                        <span class="px-2 py-0.5 text-[10px] font-black uppercase rounded-md bg-gray-100 dark:bg-gray-700 text-gray-600 dark:text-gray-300">
                            {{ entry.badge }}
                        </span>
                        <span class="text-[10px] font-bold text-indigo-500 uppercase hidden sm:inline">{{ entry.group }}</span>
                    </div>
                </button>
            </div>
        </div>
    </div>
</template>
