<script setup>
import { watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { toastState, removeToast, toast } from '@/utils/toast';

const page = usePage();

watch(
    () => page.props.flash?.success,
    (msg) => {
        if (msg) toast.success(msg);
    },
    { immediate: true }
);

watch(
    () => page.props.flash?.error,
    (msg) => {
        if (msg) toast.error(msg);
    },
    { immediate: true }
);

const styleByType = (type) => {
    if (type === 'success') {
        return {
            wrap: 'bg-emerald-50 dark:bg-emerald-950/90 border-emerald-200 dark:border-emerald-800 text-emerald-800 dark:text-emerald-200',
            icon: 'fa-solid fa-circle-check text-emerald-500',
        };
    }
    if (type === 'error') {
        return {
            wrap: 'bg-rose-50 dark:bg-rose-950/90 border-rose-200 dark:border-rose-800 text-rose-800 dark:text-rose-200',
            icon: 'fa-solid fa-circle-exclamation text-rose-500',
        };
    }
    if (type === 'warning') {
        return {
            wrap: 'bg-amber-50 dark:bg-amber-950/90 border-amber-200 dark:border-amber-800 text-amber-800 dark:text-amber-200',
            icon: 'fa-solid fa-triangle-exclamation text-amber-500',
        };
    }
    return {
        wrap: 'bg-indigo-50 dark:bg-indigo-950/90 border-indigo-200 dark:border-indigo-800 text-indigo-800 dark:text-indigo-200',
        icon: 'fa-solid fa-circle-info text-indigo-500',
    };
};
</script>

<template>
    <div
        aria-live="polite"
        class="fixed top-4 right-4 z-[250] flex flex-col gap-2.5 w-[calc(100vw-2rem)] sm:w-96 pointer-events-none"
    >
        <transition-group
            enter-active-class="transition ease-out duration-200"
            enter-from-class="opacity-0 translate-x-6 scale-95"
            enter-to-class="opacity-100 translate-x-0 scale-100"
            leave-active-class="transition ease-in duration-150"
            leave-from-class="opacity-100 translate-x-0 scale-100"
            leave-to-class="opacity-0 translate-x-6 scale-95"
        >
            <div
                v-for="item in toastState.items"
                :key="item.id"
                :class="[styleByType(item.type).wrap, 'pointer-events-auto flex items-start gap-3 p-4 rounded-2xl border shadow-xl backdrop-blur-md']"
                role="status"
            >
                <i :class="[styleByType(item.type).icon, 'text-lg mt-0.5 shrink-0']"></i>
                <p class="text-xs sm:text-sm font-bold leading-snug flex-1">{{ item.message }}</p>
                <button
                    type="button"
                    @click="removeToast(item.id)"
                    aria-label="Cerrar notificación"
                    class="text-current opacity-60 hover:opacity-100 transition-opacity p-0.5"
                >
                    <i class="fa-solid fa-xmark text-sm"></i>
                </button>
            </div>
        </transition-group>
    </div>
</template>
