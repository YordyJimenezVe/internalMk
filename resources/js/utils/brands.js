const CUSTOM_LOCAL_LOGOS = {
    cummins: '/cummins-logo.svg',
    international: '/international-logo.svg',
    mack: '/mack-logo.svg',
    daewoo: '/daewoo-logo.svg',
    weichai: '/weichai-logo.svg',
    allison: '/allison-logo.svg',
};

const SLUG_MAP = {
    toyota: 'toyota',
    totota: 'toyota',
    hyundai: 'hyundai',
    ford: 'ford',
    nissan: 'nissan',
    nissn: 'nissan',
    nissa: 'nissan',
    honda: 'honda',
    chevrolet: 'chevrolet',
    chevy: 'chevrolet',
    kia: 'kia',
    mitsubishi: 'mitsubishi',
    jeep: 'jeep',
    jeepp: 'jeep',
    volkswagen: 'volkswagen',
    vw: 'volkswagen',
    dodge: 'ram',
    dosge: 'ram',
    ram: 'ram',
    mazda: 'mazda',
    suzuki: 'suzuki',
    mercedes: 'mercedesbenz',
    bmw: 'bmw',
    mini: 'mini',
    fiat: 'fiat',
    isuzu: 'isuzu',
    caribe: 'isuzu',
    hino: 'hino',
    jmc: 'jmc',
    lexus: 'lexus',
    audi: 'audi',
    volvo: 'volvo',
    chrysler: 'chrysler',
    renault: 'renault',
    peugeot: 'peugeot',
    cummins: 'cummins',
    cumins: 'cummins',
    daewoo: 'daewoo',
    daewo: 'daewoo',
    weichai: 'weichai',
    weichay: 'weichai',
    allison: 'allison',
    alison: 'allison',
};

export function getBrandSlug(brand) {
    if (!brand) return null;
    const b = brand.toLowerCase().trim();

    if (b === 'cat' || b.startsWith('cat ') || b.includes('caterpillar') || b.includes('caterpilar')) {
        return 'caterpillar';
    }
    if (b.includes('international') || b.includes('internacional')) {
        return 'international';
    }
    if (b.includes('mack')) {
        return 'mack';
    }
    if (b.includes('daewoo') || b.includes('daewo')) {
        return 'daewoo';
    }
    if (b.includes('weichai') || b.includes('weichay')) {
        return 'weichai';
    }
    if (b.includes('allison') || b.includes('alison')) {
        return 'allison';
    }

    for (const key in SLUG_MAP) {
        if (b.includes(key)) return SLUG_MAP[key];
    }

    return null;
}

export function getBrandIconUrl(brand, attempt = 0) {
    const slug = getBrandSlug(brand);
    if (!slug) return null;

    if (CUSTOM_LOCAL_LOGOS[slug]) {
        return CUSTOM_LOCAL_LOGOS[slug];
    }

    const urls = [
        `https://cdn.simpleicons.org/${slug}/9ca3af`,
        `https://vl.imgix.net/img/${slug}-logo.png`,
        `https://logo.clearbit.com/${slug}.com`,
    ];

    return attempt < urls.length ? urls[attempt] : null;
}

export function getBrandBadgeLogoUrl(brand) {
    const slug = getBrandSlug(brand);
    if (!slug) return null;

    if (CUSTOM_LOCAL_LOGOS[slug]) {
        return CUSTOM_LOCAL_LOGOS[slug];
    }

    if (slug === 'caterpillar') {
        return `https://cdn.simpleicons.org/${slug}/000000`;
    }

    return `https://cdn.simpleicons.org/${slug}/ffffff`;
}
