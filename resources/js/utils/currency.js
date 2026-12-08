/**
 * Parsea un string numérico en formato venezolano (1.500,50) o estadounidense (1,500.50 / 450.50)
 * sin destruir los decimales.
 */
export function parseLocaleFloat(val) {
    if (val === null || val === undefined) return NaN;
    if (typeof val === 'number') return isNaN(val) ? NaN : val;

    let str = val.toString().trim();
    if (!str) return NaN;

    str = str.replace(/[^\d.,-]/g, '');
    if (!str || str === '-') return NaN;

    if (str.includes(',') && str.includes('.')) {
        const lastComma = str.lastIndexOf(',');
        const lastDot = str.lastIndexOf('.');
        if (lastDot > lastComma) {
            str = str.replace(/,/g, '');
        } else {
            str = str.replace(/\./g, '').replace(',', '.');
        }
    } else if (str.includes(',')) {
        const parts = str.split(',');
        if (parts.length > 2) {
            str = str.replace(/,/g, '');
        } else {
            str = str.replace(',', '.');
        }
    } else if (str.includes('.')) {
        const parts = str.split('.');
        if (parts.length > 2) {
            str = str.replace(/\./g, '');
        }
    }

    const parsed = parseFloat(str);
    return isNaN(parsed) ? NaN : parsed;
}

export function formatNumberEs(val) {
    const num = parseFloat(val);
    if (isNaN(num)) return '0,00';
    return num.toLocaleString('es-VE', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}
