<script setup>
import { onMounted, onUnmounted } from 'vue';

const props = defineProps({
    show: { type: Boolean, default: false },
    title: { type: String, default: 'Confirmar acción' },
    message: { type: String, default: '¿Deseas continuar con esta operación?' },
    confirmText: { type: String, default: 'Confirmar' },
    cancelText: { type: String, default: 'Cancelar' },
    variant: { type: String, default: 'danger' }, // danger | warning | primary
    processing: { type: Boolean, default: false },
});

const emit = defineEmits(['confirm', 'cancel']);

const onKeydown = (e) => {
    if (e.key === 'Escape' && props.show && !props.processing) {
        emit('cancel');
    }
};

onMounted(() => window.addEventListener('keydown', onKeydown));
onUnmounted(() => window.removeEventListener('keydown', onKeydown));

const palette = () => {
    if (props.variant === 'warning') {
        return {
            badge: 'bg-amber-50 dark:bg-amber-900/30 text-amber-500 border-amber-100 dark:border-amber-900/40',
            icon: 'fa-solid fa-triangle-exclamation',
            btn: 'bg-amber-500 hover:bg-amber-600 shadow-amber-500/20',
        };
    }
    if (props.variant === 'primary') {
        return {
            badge: 'bg-indigo-50 dark:bg-indigo-900/30 text-indigo-500 border-indigo-100 dark:border-indigo-900/40',
            icon: 'fa-solid fa-circle-question',
            btn: 'bg-indigo-600 hover:bg-indigo-700 shadow-indigo-500/20',
        };
    }
    return {
        badge: 'bg-rose-50 dark:bg-rose-900/30 text-rose-500 border-rose-100 dark:border-rose-900/40',
        icon: 'fa-solid fa-trash-can',
        btn: 'bg-rose-600 hover:bg-rose-700 shadow-rose-500/20',
    };
};
</script>

<template>
    <div
        v-if="show"
        class="fixed inset-0 z-[220] flex items-center justify-center p-4"
        role="dialog"
        aria-modal="true"
    >
        <div
            class="fixed inset-0 bg-gray-900/65 backdrop-blur-sm transition-opacity"
            @click="!processing && emit('cancel')"
        ></div>

        <div class="relative bg-white dark:bg-gray-800 rounded-3xl max-w-md w-full shadow-2xl border border-gray-100 dark:border-gray-700 overflow-hidden p-7 text-center">
            <div :class="[palette().badge, 'h-16 w-16 rounded-2xl border flex items-center justify-center mx-auto mb-5 text-2xl']">
                <i :class="palette().icon"></i>
            </div>

            <h3 class="text-xl font-black text-gray-900 dark:text-white tracking-tight mb-2">
                {{ title }}
            </h3>
            <p class="text-sm text-gray-500 dark:text-gray-400 leading-relaxed mb-7">
                {{ message }}
            </p>

            <div class="flex flex-col sm:flex-row-reverse gap-3">
                <button
                    type="button"
                    :disabled="processing"
                    @click="emit('confirm')"
                    :class="[palette().btn, 'w-full text-white font-bold py-3 px-5 rounded-xl shadow-lg transition-all active:scale-95 disabled:opacity-50 flex items-center justify-center gap-2 text-sm']"
                >
                    <i v-if="processing" class="fa-solid fa-circle-notch fa-spin"></i>
                    <span>{{ processing ? 'Procesando...' : confirmText }}</span>
                </button>
                <button
                    type="button"
                    :disabled="processing"
                    @click="emit('cancel')"
                    class="w-full bg-gray-100 dark:bg-gray-700 hover:bg-gray-200 dark:hover:bg-gray-600 text-gray-700 dark:text-gray-200 font-bold py-3 px-5 rounded-xl transition-all text-sm"
                >
                    {{ cancelText }}
                </button>
            </div>
        </div>
    </div>
</template>
