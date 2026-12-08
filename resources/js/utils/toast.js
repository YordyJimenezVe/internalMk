import { reactive } from 'vue';

let nextId = 1;

export const toastState = reactive({
    items: [],
});

export function removeToast(id) {
    const idx = toastState.items.findIndex((item) => item.id === id);
    if (idx !== -1) {
        toastState.items.splice(idx, 1);
    }
}

export function pushToast(message, type = 'info', duration = 4500) {
    if (!message) return;
    const id = nextId++;
    toastState.items.push({ id, message: String(message), type });
    if (duration > 0) {
        setTimeout(() => removeToast(id), duration);
    }
    return id;
}

export const toast = {
    success: (msg, duration = 4000) => pushToast(msg, 'success', duration),
    error: (msg, duration = 6000) => pushToast(msg, 'error', duration),
    warning: (msg, duration = 5000) => pushToast(msg, 'warning', duration),
    info: (msg, duration = 4000) => pushToast(msg, 'info', duration),
};
