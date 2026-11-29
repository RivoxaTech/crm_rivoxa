/** Rupees are shown as whole numbers: no paisa. */
export const fmt = (n) => Math.round(Number(n) || 0).toLocaleString('en-US');
/** Up to two decimals, for dollars, rates and quantities where the cents matter. */
export const fmtDec = (n) => {
    const v = Math.round((Number(n) || 0) * 100) / 100;

    return v.toLocaleString('en-US', { minimumFractionDigits: Number.isInteger(v) ? 0 : 2, maximumFractionDigits: 2 });
};
export const rs = (n) => {
    const v = Math.round(Number(n) || 0);

    return `${v < 0 ? '−' : ''}Rs ${fmt(Math.abs(v))}`;
};
export const short = (n) => {
    const a = Math.abs(n);

    return a >= 1e6 ? `${+(n / 1e6).toFixed(1)}M` : a >= 1e3 ? `${+(n / 1e3).toFixed(1)}k` : `${n}`;
};
const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
export const date = (d) => {
    if (!d) return '—';
    const [y, m, day] = String(d).slice(0, 10).split('-');

    return `${+day} ${MONTHS[+m - 1]} ${y}`;
};
export const today = () => new Date().toISOString().slice(0, 10);
export const thisMonth = () => today().slice(0, 7);

export const KINDS = { website: 'Website', domain: 'Domain', hosting: 'Hosting', images: 'Images', addon: 'Add-on', other: 'Other' };
export const PALETTE = ['#141414', '#e3161e', '#6b7280', '#b7791f', '#1d6b3a', '#2563eb', '#7c3aed', '#0e7490', '#b8bcc4'];
export const METHODS = { bank: 'Bank transfer', cash: 'Cash', easypaisa: 'Easypaisa', jazzcash: 'JazzCash', cheque: 'Cheque', other: 'Other' };

export const blankItem = () => ({
    name: '', description: '', short_label: '', rate_text: '', kind: 'Other', billing: 'fixed', unit: '', unit_price: '',
    quantity: '', amount: '', cost: '', is_free: false, is_addon: false, service: null,
});

/** Domain / hosting details asked for when a quoted line sells one. */
export const blankService = () => ({ name: '', provider: '', purchased_on: '', years: '', expires_on: '' });

/** 'domain' | 'hosting' | null: does a line of this kind need its details recorded? The service list decides; old line kinds are guessed. */
export const trackOf = (kind, catalog = []) => {
    const k = String(kind || '').trim().toLowerCase();
    const c = catalog.find((x) => x.name.trim().toLowerCase() === k);
    if (c) return c.tracks || null;

    return k.includes('domain') ? 'domain' : k.includes('hosting') || k.includes('server') ? 'hosting' : null;
};

/** purchased date + whole years -> the day it expires (the day before the anniversary), '' when unknown. */
export const expiryFrom = (purchased, years) => {
    if (!purchased || !years) return '';
    const d = new Date(`${purchased}T00:00:00`);
    d.setFullYear(d.getFullYear() + Number(years));
    d.setDate(d.getDate() - 1);

    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
};

/** A USD project never takes the catalog's rupee prices (they are quoted per client), but our cost is rupees either way. */
export const fromCatalog = (c, currency = 'PKR') => ({
    ...blankItem(), name: c.name, description: c.description || '', short_label: c.short_label || '', rate_text: currency === 'USD' ? '' : c.rate_text || '',
    kind: c.kind || c.name, billing: c.billing, unit: c.unit || '', unit_price: currency === 'USD' ? '' : c.unit_price ?? '', cost: c.cost ?? '',
});

/** Editing an existing line: show the stored amount only when it was typed in by hand. */
export const toForm = (it) => ({
    ...blankItem(), ...it,
    description: it.description || '', short_label: it.short_label || '', rate_text: it.rate_text || '', unit: it.unit || '',
    quantity: it.quantity ?? '', cost: it.cost ?? '',
    amount: it.billing === 'per_unit' && it.quantity === null && it.amount !== null ? it.amount : '',
    service: it.service ? { ...blankService(), name: it.service.name || '', provider: it.service.provider || '', purchased_on: it.service.purchased_on || '', expires_on: it.service.expires_on || '' } : null,
});

const num = (v) => (v === '' || v === null || v === undefined ? null : Number(v));
const serviceBody = (s) => {
    const body = { name: s?.name || null, provider: s?.provider || null, purchased_on: s?.purchased_on || null, expires_on: s?.expires_on || null };

    return Object.values(body).some(Boolean) ? body : null;
};
export const toPayload = (f) => ({
    ...f, unit_price: num(f.unit_price) ?? 0, quantity: num(f.quantity), amount: num(f.amount), cost: num(f.cost) ?? 0,
    description: f.description || null, short_label: f.short_label || null, rate_text: f.rate_text || null, unit: f.unit || null,
    service: serviceBody(f.service),
});

/** Legacy type keys (website, domain...) become readable; new types are already service names. */
export const kindLabel = (k) => KINDS[k] || k;

/** Live total of an unsaved item: null means "decided on delivery". */
export const calcAmount = (f) => {
    if (f.is_free) return 0;
    if (f.amount !== '' && f.amount !== null) return Number(f.amount);
    if (f.billing === 'fixed') return Number(f.unit_price) || 0;

    return f.quantity === '' || f.quantity === null ? null : (Number(f.unit_price) || 0) * Number(f.quantity);
};

export const rateOf = (it) => it.rate_text || (it.unit_price > 0 ? fmtDec(it.unit_price) + (it.billing === 'per_unit' ? ` / ${it.unit || 'unit'}` : '') : '—');
export const amountOf = (it, cur = 'PKR') => (it.is_free ? 'Free' : it.amount === null ? 'On delivery' : money(it.amount, cur));

/** Same thresholds as the backend, for the badge colours. */
export const stateTone = (s) => ({ expired: 'red', soon: 'amber', ok: 'green', none: '' }[s] || '');
export const daysText = (d) => (d === null ? 'No date' : d < 0 ? `Expired ${-d}d ago` : d === 0 ? 'Expires today' : `${d} days left`);

/* ---------- currency ---------- */
export const CURRENCIES = { PKR: 'Pakistani Rupee (PKR)', USD: 'US Dollar (USD)' };
export const isUsd = (c) => c === 'USD';
/** Symbol used inside field labels: "Price (Rs)" / "Price ($)". */
export const sym = (c) => (isUsd(c) ? '$' : 'Rs');
export const usd = (n) => `${Number(n) < 0 ? '−' : ''}${fmtDec(Math.abs(Number(n) || 0))}`;
/** Amount in the project's own currency: Rs 35,000 or $560. */
export const money = (n, c) => (isUsd(c) ? usd(n) : rs(n));
/** Dollars and the rupees that came in for them, side by side: "$560 | Rs 142,000". */
export const both = (usdAmount, pkrAmount) => `${usd(usdAmount)} | ${rs(pkrAmount)}`;
/** PKR per USD, e.g. 253.57 */
export const rateText = (r) => (r ? `Rs ${Number(r).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} / $1` : '—');
