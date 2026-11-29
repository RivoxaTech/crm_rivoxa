<script setup>
import { computed, onMounted, watch } from 'vue';
import { loadCatalog, state } from '../store';
import { blankService, expiryFrom, fmtDec, kindLabel, money, sym, trackOf } from '../utils';

const f = defineModel({ required: true });
// catalog = editing the price list itself: no service picker, price and cost are optional
const props = defineProps({ catalog: Boolean, currency: { type: String, default: 'PKR' } });

onMounted(() => !props.catalog && loadCatalog());

// a domain or hosting line asks for its details (optional): they end up in the Domains & hosting list
const track = computed(() => (props.catalog ? null : trackOf(f.value.kind, state.catalog || [])));
watch(track, (t) => {
    if (t && !f.value.service) f.value.service = blankService();
}, { immediate: true });
const setExpiry = () => {
    const s = f.value.service;
    if (s?.purchased_on && s?.years) s.expires_on = expiryFrom(s.purchased_on, s.years);
};

const hint = computed(() => {
    if (f.value.is_free) return 'Shown as Free';
    if (f.value.amount !== '' && f.value.amount !== null) return `Total charged: ${money(f.value.amount, props.currency)}`;
    if (f.value.billing === 'fixed') return `Total charged: ${money(f.value.unit_price || 0, props.currency)}`;
    if (f.value.quantity === '' || f.value.quantity === null) return 'Charged on delivery';

    return `${fmtDec(f.value.quantity)} × ${fmtDec(f.value.unit_price || 0)} = ${money(f.value.quantity * (f.value.unit_price || 0), props.currency)}`;
});

/** Picking a service fills the blanks (never overwrites what was typed). */
function pickService() {
    const c = (state.catalog || []).find((x) => x.name === f.value.kind);
    if (!c) return;
    const v = f.value;
    v.name ||= c.name;
    v.description ||= c.description || '';
    v.billing = c.billing;
    v.unit ||= c.unit || '';
    v.short_label ||= c.short_label || '';
    // our cost is always rupees, so the price list cost applies everywhere; the selling price and its wording are
    // rupees too, so a dollar project is quoted from scratch
    if (v.cost === '' && c.cost != null) v.cost = c.cost;
    if (props.currency === 'USD') return;
    v.rate_text ||= c.rate_text || '';
    if (v.unit_price === '' && c.unit_price != null) v.unit_price = c.unit_price;
}
</script>

<template>
    <div class="form-grid">
        <div class="field span-2"><label>Item name</label><input v-model="f.name" class="input" placeholder="e.g. Website Development" required /></div>
        <div v-if="!catalog" class="field"><label>Service</label>
            <select v-model="f.kind" class="select" @change="pickService">
                <option v-for="c in state.catalog || []" :key="c.id" :value="c.name">{{ c.name }}</option>
                <option v-if="f.kind && !(state.catalog || []).some((c) => c.name === f.kind) && f.kind !== 'Other'" :value="f.kind">{{ kindLabel(f.kind) }}</option>
                <option value="Other">Other</option>
            </select>
        </div>
        <div class="field"><label>Pricing</label>
            <select v-model="f.billing" class="select"><option value="fixed">Fixed price</option><option value="per_unit">Per unit (e.g. per image)</option></select>
        </div>
        <div class="field span-2"><label>Description on invoice</label><input v-model="f.description" class="input" placeholder="Shown under the item name" /></div>

        <template v-if="f.billing === 'fixed'">
            <div class="field"><label>Price ({{ sym(currency) }}){{ catalog ? ' · optional' : '' }}</label><input v-model="f.unit_price" type="number" min="0" step="any" class="input" :required="!catalog && !f.is_free" placeholder="Set the price" /></div>
        </template>
        <template v-else>
            <div class="field"><label>Rate per unit ({{ sym(currency) }}){{ catalog ? ' · optional' : '' }}</label><input v-model="f.unit_price" type="number" min="0" step="any" class="input" :required="!catalog && !f.is_free" placeholder="Set the rate" /></div>
            <div class="field"><label>Unit name</label><input v-model="f.unit" class="input" placeholder="image" /></div>
            <div v-if="!catalog" class="field"><label>Quantity (empty = on delivery)</label><input v-model="f.quantity" type="number" min="0" step="any" class="input" /></div>
        </template>
        <div class="field"><label>Our cost (Rs){{ catalog ? ' · optional' : '' }}</label><input v-model="f.cost" type="number" min="0" step="any" class="input" :required="!catalog" placeholder="0 if nothing" /></div>

        <div v-if="catalog" class="field"><label>Renewal tracking</label>
            <select v-model="f.tracks" class="select"><option value="">None</option><option value="domain">Domain: ask for domain details</option><option value="hosting">Hosting: ask for server details</option></select>
        </div>

        <div v-if="track && f.service" class="span-2 itemcard">
            <div class="lbl">{{ track === 'domain' ? 'Domain details' : 'Hosting details' }} · optional</div>
            <div class="form-grid">
                <div class="field"><label>{{ track === 'domain' ? 'Domain name' : 'Plan / server name' }}</label><input v-model="f.service.name" class="input" :placeholder="track === 'domain' ? 'example.com' : 'Shared hosting'" /></div>
                <div class="field"><label>Provider</label><input v-model="f.service.provider" class="input" :placeholder="track === 'domain' ? 'Where it is registered' : 'Where it is hosted'" /></div>
                <div class="field"><label>Purchased on</label><input v-model="f.service.purchased_on" type="date" class="input" @change="setExpiry" /></div>
                <div class="field"><label>For how long</label>
                    <select v-model="f.service.years" class="select" @change="setExpiry"><option value="">Pick to set the end date</option><option v-for="y in 10" :key="y" :value="y">{{ y }} year{{ y > 1 ? 's' : '' }}</option></select>
                </div>
                <div class="field span-2"><label>Expires on</label><input v-model="f.service.expires_on" type="date" class="input" /></div>
            </div>
        </div>

        <div v-if="!catalog" class="span-2 row wrap" style="gap: 22px">
            <label class="check"><input v-model="f.is_free" type="checkbox" /> Free of charge</label>
            <label class="check"><input v-model="f.is_addon" type="checkbox" /> Add-on</label>
            <span class="muted small">{{ hint }}</span>
        </div>

        <details v-if="!catalog" class="more span-2">
            <summary>Invoice wording (optional)</summary>
            <div class="form-grid" style="margin-top: 10px">
                <div class="field"><label>Rate text</label><input v-model="f.rate_text" class="input" placeholder="e.g. 15,700 / 3 yrs" /></div>
                <div class="field"><label>Label for the totals box</label><input v-model="f.short_label" class="input" placeholder="e.g. Image / logo changes" /></div>
                <div v-if="f.billing === 'per_unit'" class="field span-2"><label>Override total ({{ sym(currency) }})</label><input v-model="f.amount" type="number" min="0" step="any" class="input" placeholder="Only if total ≠ quantity × rate" /></div>
            </div>
        </details>
    </div>
</template>
