<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import Icon from '../components/Icon.vue';
import Badge from '../components/Badge.vue';
import Modal from '../components/Modal.vue';
import ItemFields from '../components/ItemFields.vue';
import ExpenseForm from '../components/ExpenseForm.vue';
import InvoiceActions from '../components/InvoiceActions.vue';
import { api, errMsg } from '../api';
import { askConfirm, loadCatalog, state, toast } from '../store';
import { METHODS, amountOf, blankItem, date, fmt, fromCatalog, money, rateOf, rateText, rs, thisMonth, today, toForm, toPayload, usd } from '../utils';

const route = useRoute();
const router = useRouter();
const d = ref(null);
const tab = ref('items');
const catalog = computed(() => state.catalog || []);
const busy = ref(false);

const load = async () => {
    d.value = (await api.get(`/projects/${route.params.id}`)).data;
    if (d.value.project.status === 'closed' && tab.value === 'items' && !loaded) tab.value = 'split';
    loaded = true;
};
let loaded = false;
onMounted(async () => {
    await load();
    loadCatalog();
});

const p = computed(() => d.value.project);
const s = computed(() => d.value.summary);
const closed = computed(() => p.value.status === 'closed');
const cur = computed(() => p.value.currency);
const isUsd = computed(() => cur.value === 'USD');
const pk = computed(() => s.value.pkr);
/** Amount in the project's own currency: Rs 35,000 or $560. */
const m = (n) => money(n, cur.value);
/** What a rupee amount is worth in dollars at this project's rate: for information, null until some rupees arrive. */
const inUsd = (n) => (pk.value?.rate ? usd(n / pk.value.rate) : null);
const paidPct = computed(() => (s.value.billed ? Math.min(100, (s.value.paid / s.value.billed) * 100) : 0));
const rupeeProfit = computed(() => (closed.value ? p.value.final_profit : isUsd.value ? pk.value.expected_profit : s.value.profit));
const itemCosts = computed(() => d.value.items.reduce((a, i) => a + (+i.cost || 0), 0));

async function run(fn, ok) {
    busy.value = true;
    try {
        await fn();
        if (ok) toast(ok);
        await load();
        return true;
    } catch (e) {
        toast(errMsg(e), 'error');
        return false;
    } finally {
        busy.value = false;
    }
}

/* ---------- items ---------- */
const itemForm = ref(null);
const pick = ref('');
function addItem(addon = false) {
    const c = catalog.value.find((x) => x.id === pick.value);
    itemForm.value = { ...(c ? fromCatalog(c, cur.value) : blankItem()), is_addon: addon };
    pick.value = '';
}
async function saveItem() {
    const f = itemForm.value;
    const ok = await run(() => (f.id ? api.put(`/items/${f.id}`, toPayload(f)) : api.post(`/projects/${p.value.id}/items`, toPayload(f))), 'Item saved');
    if (ok) itemForm.value = null;
}
async function delItem(it) {
    if (await askConfirm({ title: 'Remove item', message: `Remove "${it.name}" from this quote?`, ok: 'Remove', danger: true })) run(() => api.delete(`/items/${it.id}`), 'Item removed');
}

/* ---------- payments ---------- */
const payForm = ref(null);
const file = ref(null);
const newPayment = () => (payForm.value = { id: null, amount: s.value.balance > 0 ? s.value.balance : '', pkr_amount: '', method: 'bank', paid_at: today(), label: '', reference: '', note: '', has_receipt: false });
/** Rate this payment alone gives (rupees received ÷ dollars it settles). */
const payRate = computed(() => (payForm.value?.amount > 0 && payForm.value?.pkr_amount > 0 ? payForm.value.pkr_amount / payForm.value.amount : null));
async function savePayment() {
    const f = payForm.value;
    const body = new FormData();
    ['amount', 'pkr_amount', 'method', 'paid_at', 'label', 'reference', 'note'].forEach((k) => body.append(k, f[k] ?? ''));
    if (file.value) body.append('receipt', file.value);
    const ok = await run(() => (f.id ? api.post(`/payments/${f.id}`, body) : api.post(`/projects/${p.value.id}/payments`, body)), 'Payment saved');
    if (ok) payForm.value = file.value = null;
}
async function delPayment(x) {
    if (await askConfirm({ title: 'Delete payment', message: `Delete the ${m(x.amount)} payment?`, ok: 'Delete', danger: true })) run(() => api.delete(`/payments/${x.id}`), 'Payment deleted');
}

/* ---------- expenses (always rupees) ---------- */
const expForm = ref(null);
const reimburse = async (e) => (await askConfirm({ title: 'Reimburse partner', message: `Pay ${rs(e.amount)} back to ${e.partner?.name} from the company account?`, ok: 'Reimburse' })) && run(() => api.post(`/expenses/${e.id}/reimburse`), 'Reimbursed');
const undo = (e) => run(() => api.delete(`/expenses/${e.id}/reimburse`), 'Reimbursement undone');
async function delExpense(e) {
    if (await askConfirm({ title: 'Delete expense', message: `Delete "${e.title}"?`, ok: 'Delete', danger: true })) run(() => api.delete(`/expenses/${e.id}`), 'Expense deleted');
}

/* ---------- partner advances (profit taken before the project closes) ---------- */
const advForm = ref(null);
const room = computed(() => d.value.advance_room || []);
const roomOf = (id) => room.value.find((x) => x.partner_id === id);
function newAdvance(partnerId = null) {
    const first = (partnerId && roomOf(partnerId)) || room.value.find((x) => x.available > 0) || room.value[0];
    advForm.value = { partner_id: first?.partner_id ?? null, amount: first?.available || '', given_on: today(), method: 'bank', note: '' };
}
const pickAdvancePartner = () => (advForm.value.amount = roomOf(advForm.value.partner_id)?.available || '');
async function saveAdvance() {
    const ok = await run(() => api.post(`/projects/${p.value.id}/advances`, advForm.value), 'Advance recorded');
    if (ok) advForm.value = null;
}
async function delAdvance(a) {
    if (await askConfirm({ title: 'Remove advance', message: `Remove the ${rs(a.amount)} advance to ${a.partner?.name}? It goes back into the company account.`, ok: 'Remove', danger: true })) run(() => api.delete(`/advances/${a.id}`), 'Advance removed');
}

/* ---------- invoices ---------- */
const inv = ref(null);
async function openInvoice() {
    const period = p.value.type === 'monthly' ? thisMonth() : null;
    inv.value = { period, ...(await fetchPreview(period)) };
}
async function fetchPreview(period) {
    const { data } = await api.get(`/projects/${p.value.id}/invoice-preview`, { params: { period } });

    return { snap: data.snapshot, issue_date: data.issue_date, payment_terms: data.payment_terms, note: data.snapshot.note, payment_record: data.snapshot.payment_record };
}
watch(() => inv.value?.period, async (v, o) => {
    if (inv.value && o !== undefined && v) Object.assign(inv.value, await fetchPreview(v));
});
async function createInvoice() {
    const f = inv.value;
    const ok = await run(() => api.post(`/projects/${p.value.id}/invoices`, { issue_date: f.issue_date, payment_terms: f.payment_terms, period: f.period, note: f.note, payment_record: f.payment_record }), 'Invoice created');
    if (ok) {
        inv.value = null;
        tab.value = 'invoices';
    }
}
async function delInvoice(i) {
    if (await askConfirm({ title: 'Delete invoice', message: `Delete invoice ${i.number}? Its number will not be reused unless it is the latest one.`, ok: 'Delete', danger: true })) run(() => api.delete(`/invoices/${i.id}`), 'Invoice deleted');
}
const billMonth = ref(thisMonth());
const billPeriod = () => run(() => api.post(`/projects/${p.value.id}/bill-period`, { period: billMonth.value }), 'Month billed');

/* ---------- close / edit ---------- */
const closing = ref(false);
async function closeProject() {
    const ok = await run(() => api.post(`/projects/${p.value.id}/close`), 'Project closed');
    if (ok) {
        closing.value = false;
        tab.value = 'split';
    }
}
async function reopen() {
    if (await askConfirm({ title: 'Reopen project', message: 'This removes the profit shares so you can make changes. Continue?', ok: 'Reopen' })) {
        if (await run(() => api.post(`/projects/${p.value.id}/reopen`), 'Project reopened')) tab.value = 'items';
    }
}
async function removeProject() {
    if (!(await askConfirm({ title: 'Delete project', message: 'Delete this project with all its items, payments, expenses and invoices?', ok: 'Delete', danger: true }))) return;
    try {
        await api.delete(`/projects/${p.value.id}`);
        router.push('/projects');
    } catch (e) {
        toast(errMsg(e), 'error');
    }
}
const shareStatus = (x) => (x.paid_amount <= 0 ? ['Unpaid', 'amber'] : x.paid_amount >= x.amount ? ['Paid', 'green'] : ['Part paid', 'blue']);
const advanced = computed(() => d.value.advances.reduce((a, x) => a + x.amount, 0));
</script>

<template>
    <div v-if="!d" class="empty">Loading…</div>
    <template v-else>
        <router-link :to="`/clients/${p.client_id}`" class="back"><Icon name="back" :size="14" /> {{ p.client.name }}</router-link>
        <div class="page-head">
            <div>
                <h1>{{ p.title }}</h1>
                <p class="sub row wrap" style="gap: 6px; margin-top: 5px">
                    <Badge :tone="closed ? 'dark' : 'green'">{{ closed ? 'Closed' : 'Active' }}</Badge>
                    <Badge>{{ p.type === 'monthly' ? 'Monthly' : 'One-time' }}</Badge>
                    <Badge v-if="isUsd" tone="amber">USD</Badge>
                    <Badge tone="blue">{{ p.split_mode === 'half' ? '50% partners · 50% company' : 'Equal 3 ways' }}</Badge>
                    <span>{{ date(p.start_date) }}</span>
                </p>
            </div>
            <div class="row wrap">
                <button v-if="!closed" class="btn" @click="router.push(`/projects/${p.id}/edit`)"><Icon name="edit" :size="14" /> Edit</button>
                <button v-if="!closed" class="btn btn-danger" @click="removeProject"><Icon name="trash" :size="14" /></button>
                <button class="btn" :disabled="!d.items.length" @click="openInvoice"><Icon name="file" :size="14" /> Invoice</button>
                <button v-if="!closed" class="btn btn-dark" @click="closing = true"><Icon name="lock" :size="14" /> Close project</button>
                <button v-else class="btn" @click="reopen"><Icon name="unlock" :size="14" /> Reopen</button>
            </div>
        </div>

        <div class="card">
            <div class="summary">
                <div><div class="l">Quoted</div><div class="v">{{ m(s.billed) }}</div><div v-if="s.pending_items" class="s red">+ {{ s.pending_items }} on delivery</div></div>
                <div>
                    <div class="l">Paid</div><div class="v green">{{ m(s.paid) }}</div>
                    <div v-if="isUsd" class="s">{{ pk.received ? `${rs(pk.received)} · ${rateText(pk.rate)}` : 'Rupees pending' }}</div>
                    <div v-else class="bar" style="margin-top: 6px"><i :style="{ width: paidPct + '%', background: '#1d6b3a' }"></i></div>
                </div>
                <div><div class="l">Balance</div><div class="v" :class="{ red: s.balance > 0 }">{{ m(s.balance) }}</div></div>
                <div><div class="l">Expenses</div><div class="v">{{ rs(s.expenses) }}</div><div v-if="isUsd && s.expenses && pk.rate" class="s">≈ {{ inUsd(s.expenses) }}</div></div>
                <div>
                    <div class="l">{{ closed ? 'Final profit' : 'Expected profit' }}</div>
                    <div class="v">{{ rupeeProfit === null || rupeeProfit === undefined ? '—' : rs(rupeeProfit) }}</div>
                    <div v-if="isUsd && closed" class="s">at {{ rateText(p.final_rate) }}</div>
                </div>
            </div>
        </div>

        <!-- profit made so far, and what each partner may draw before the project closes -->
        <div v-if="!closed" class="card mt">
            <div class="row spread wrap" style="padding: 9px 14px; gap: 10px 22px">
                <div class="row wrap" style="gap: 6px 26px">
                    <div><div class="muted small">Profit so far</div><b class="fig">{{ rs(s.realized) }}</b></div>
                    <div v-for="x in room" :key="x.partner_id"><div class="muted small">{{ x.name }}</div><b class="fig">{{ rs(x.available) }}</b><span v-if="x.taken" class="muted small fig"> · took {{ fmt(x.taken) }}</span></div>
                    <div><div class="muted small">Company</div><b class="fig">{{ rs(d.company_so_far) }}</b></div>
                </div>
                <button class="btn btn-sm" :disabled="!room.some((x) => x.available > 0)" @click="newAdvance()"><Icon name="coins" :size="13" /> Partner advance</button>
            </div>
        </div>

        <div v-if="s.pending_items && !closed" class="alert mt"><Icon name="alert" :size="15" /><div>{{ s.pending_items }} item(s) charged on delivery. Enter the quantity once delivered.</div></div>

        <div class="tabs mt-lg">
            <button class="tab" :class="{ active: tab === 'items' }" @click="tab = 'items'">Items<span class="n">{{ d.items.length }}</span></button>
            <button class="tab" :class="{ active: tab === 'payments' }" @click="tab = 'payments'">Payments<span class="n">{{ d.payments.length }}</span></button>
            <button class="tab" :class="{ active: tab === 'expenses' }" @click="tab = 'expenses'">Expenses<span class="n">{{ d.expenses.length }}</span></button>
            <button class="tab" :class="{ active: tab === 'advances' }" @click="tab = 'advances'">Advances<span class="n">{{ d.advances.length }}</span></button>
            <button class="tab" :class="{ active: tab === 'invoices' }" @click="tab = 'invoices'">Invoices<span class="n">{{ d.invoices.length }}</span></button>
            <button v-if="closed" class="tab" :class="{ active: tab === 'split' }" @click="tab = 'split'">Profit split</button>
        </div>

        <!-- ITEMS -->
        <div v-if="tab === 'items'" class="card">
            <div v-if="!closed" class="card-head">
                <h3>Quoted items</h3>
                <div class="row">
                    <select v-model="pick" class="select" style="width: 200px" @change="addItem(false)"><option value="">+ From services…</option><option v-for="c in catalog" :key="c.id" :value="c.id">{{ c.name }}</option></select>
                    <button class="btn" @click="addItem(false)"><Icon name="plus" :size="14" /> Custom</button>
                    <button class="btn" @click="addItem(true)"><Icon name="plus" :size="14" /> Add-on</button>
                </div>
            </div>
            <div v-if="!d.items.length" class="empty"><b>No items yet</b></div>
            <div v-else class="table-wrap">
                <table class="t">
                    <thead><tr><th>#</th><th>Item</th><th class="num">Rate</th><th class="num">Amount</th><th class="num">Our cost</th><th v-if="!isUsd" class="num">Profit</th><th v-if="!closed"></th></tr></thead>
                    <tbody>
                        <tr v-for="(it, i) in d.items" :key="it.id">
                            <td class="muted">{{ String(i + 1).padStart(2, '0') }}</td>
                            <td><b>{{ it.name }}</b> <Badge v-if="it.is_addon" tone="blue">Add-on</Badge><div v-if="it.description || it.period" class="sub">{{ it.description }}<span v-if="it.period"> · {{ it.period }}</span></div>
                                <div v-if="it.service" class="sub"><Icon name="globe" :size="11" /> {{ it.service.name }}<span v-if="it.service.provider"> · {{ it.service.provider }}</span><span v-if="it.service.expires_on"> · expires {{ date(it.service.expires_on) }}</span></div></td>
                            <td class="num">{{ rateOf(it) }}</td>
                            <td class="num strong" :class="{ red: it.amount === null && !it.is_free }">{{ amountOf(it, cur) }}</td>
                            <td class="num muted">{{ it.cost ? rs(it.cost) : '—' }}</td>
                            <td v-if="!isUsd" class="num" :class="it.amount === null ? 'faint' : it.amount - it.cost >= 0 ? 'green' : 'red'">{{ it.amount === null ? '—' : rs(it.amount - it.cost) }}</td>
                            <td v-if="!closed" class="actions">
                                <button v-if="it.amount === null && !it.is_free" class="btn btn-sm" @click="itemForm = toForm(it)">Set quantity</button>
                                <button class="btn btn-sm btn-icon" @click="itemForm = toForm(it)"><Icon name="edit" :size="13" /></button>
                                <button class="btn btn-sm btn-icon btn-danger" @click="delItem(it)"><Icon name="trash" :size="13" /></button>
                            </td>
                        </tr>
                    </tbody>
                    <tfoot><tr><td colspan="3">Total</td><td class="num">{{ m(s.billed) }}</td><td class="num">{{ rs(itemCosts) }}</td><td v-if="!isUsd" class="num">{{ rs(s.billed - itemCosts) }}</td><td v-if="!closed"></td></tr></tfoot>
                </table>
            </div>
        </div>

        <!-- PAYMENTS -->
        <div v-if="tab === 'payments'" class="card">
            <div v-if="!closed" class="card-head"><h3>Payments received</h3><button class="btn btn-primary" @click="newPayment"><Icon name="plus" :size="14" /> Record payment</button></div>
            <div v-if="!d.payments.length" class="empty"><b>No payments yet</b></div>
            <div v-else class="table-wrap">
                <table class="t">
                    <thead><tr><th>Date</th><th>Details</th><th>Method</th><th>Receipt</th><th v-if="isUsd" class="num">Rupees received</th><th class="num">{{ isUsd ? 'Amount (USD)' : 'Amount' }}</th><th v-if="!closed"></th></tr></thead>
                    <tbody>
                        <tr v-for="x in d.payments" :key="x.id">
                            <td>{{ date(x.paid_at) }}</td>
                            <td><b>{{ x.label || 'Payment' }}</b><div v-if="x.reference || x.note" class="sub">{{ x.reference || x.note }}</div></td>
                            <td>{{ METHODS[x.method] }}</td>
                            <td><a v-if="x.has_receipt" :href="`/api/payments/${x.id}/receipt`" target="_blank" class="row small" style="gap: 5px"><Icon name="clip" :size="13" /> View</a><span v-else class="faint">—</span></td>
                            <td v-if="isUsd" class="num"><template v-if="x.pkr_amount">{{ rs(x.pkr_amount) }}<div class="sub">{{ rateText(x.pkr_amount / x.amount) }}</div></template><Badge v-else tone="amber">Pending</Badge></td>
                            <td class="num strong green">{{ m(x.amount) }}</td>
                            <td v-if="!closed" class="actions"><button class="btn btn-sm btn-icon" @click="payForm = { ...x, pkr_amount: x.pkr_amount ?? '', label: x.label || '', reference: x.reference || '', note: x.note || '' }"><Icon name="edit" :size="13" /></button> <button class="btn btn-sm btn-icon btn-danger" @click="delPayment(x)"><Icon name="trash" :size="13" /></button></td>
                        </tr>
                    </tbody>
                    <tfoot><tr><td colspan="4">Total received</td><td v-if="isUsd" class="num">{{ rs(pk.received) }}</td><td class="num">{{ m(s.paid) }}</td><td v-if="!closed"></td></tr></tfoot>
                </table>
            </div>
        </div>

        <!-- EXPENSES -->
        <div v-if="tab === 'expenses'" class="card">
            <div v-if="!closed" class="card-head"><h3>Project expenses</h3><button class="btn btn-primary" @click="expForm = {}"><Icon name="plus" :size="14" /> Add expense</button></div>
            <div v-if="!d.expenses.length" class="empty"><b>No expenses</b></div>
            <div v-else class="table-wrap">
                <table class="t">
                    <thead><tr><th>Date</th><th>Expense</th><th>Paid by</th><th class="num">Amount (Rs)</th><th></th></tr></thead>
                    <tbody>
                        <tr v-for="e in d.expenses" :key="e.id">
                            <td>{{ date(e.spent_on) }}</td>
                            <td><b>{{ e.title }}</b><div class="sub">{{ e.reason }}</div></td>
                            <td>
                                <template v-if="e.paid_by === 'company'">Company</template>
                                <template v-else>{{ e.partner?.name }} <Badge :tone="e.reimbursed_on ? 'green' : 'amber'">{{ e.reimbursed_on ? 'Reimbursed ' + date(e.reimbursed_on) : 'To reimburse' }}</Badge></template>
                            </td>
                            <td class="num strong">{{ rs(e.amount) }}<div v-if="isUsd && pk.rate" class="sub">≈ {{ inUsd(e.amount) }}</div></td>
                            <td class="actions">
                                <template v-if="e.paid_by === 'partner'">
                                    <button v-if="!e.reimbursed_on" class="btn btn-sm" @click="reimburse(e)">Reimburse</button>
                                    <button v-else-if="!closed" class="btn btn-sm btn-ghost" @click="undo(e)">Undo</button>
                                </template>
                                <template v-if="!closed && !e.reimbursed_on">
                                    <button class="btn btn-sm btn-icon" @click="expForm = { ...e }"><Icon name="edit" :size="13" /></button>
                                    <button class="btn btn-sm btn-icon btn-danger" @click="delExpense(e)"><Icon name="trash" :size="13" /></button>
                                </template>
                            </td>
                        </tr>
                    </tbody>
                    <tfoot><tr><td colspan="3">Total</td><td class="num">{{ rs(s.expenses) }}<div v-if="isUsd && s.expenses && pk.rate" class="sub">≈ {{ inUsd(s.expenses) }}</div></td><td></td></tr></tfoot>
                </table>
            </div>
        </div>

        <!-- ADVANCES -->
        <div v-if="tab === 'advances'" class="card">
            <div class="card-head"><h3>Partner advances</h3><button v-if="!closed" class="btn btn-primary" :disabled="!room.some((x) => x.available > 0)" @click="newAdvance()"><Icon name="plus" :size="14" /> Give advance</button></div>
            <div v-if="!d.advances.length" class="empty"><b>No advances</b></div>
            <div v-else class="table-wrap">
                <table class="t">
                    <thead><tr><th>Date</th><th>Partner</th><th>Method</th><th>Note</th><th class="num">Amount</th><th v-if="!closed"></th></tr></thead>
                    <tbody>
                        <tr v-for="a in d.advances" :key="a.id">
                            <td>{{ date(a.given_on) }}</td><td><b>{{ a.partner?.name }}</b></td><td>{{ METHODS[a.method] }}</td><td class="muted">{{ a.note || '—' }}</td>
                            <td class="num strong">{{ rs(a.amount) }}</td>
                            <td v-if="!closed" class="actions"><button class="btn btn-sm btn-icon btn-danger" @click="delAdvance(a)"><Icon name="trash" :size="13" /></button></td>
                        </tr>
                    </tbody>
                    <tfoot><tr><td colspan="4">Total advanced</td><td class="num">{{ rs(advanced) }}</td><td v-if="!closed"></td></tr></tfoot>
                </table>
            </div>
        </div>

        <!-- INVOICES -->
        <div v-if="tab === 'invoices'" class="stack">
            <div v-if="p.type === 'monthly' && !closed" class="card card-pad row wrap">
                <div class="grow"><b>Bill a month</b></div>
                <input v-model="billMonth" type="month" class="input" style="width: 160px" />
                <button class="btn btn-primary" :disabled="busy" @click="billPeriod">Bill this month</button>
                <span v-if="p.auto_generate" class="badge green">Auto on day {{ p.billing_day }}</span>
            </div>
            <div class="card">
                <div class="card-head"><h3>Invoices</h3><button class="btn" :disabled="!d.items.length" @click="openInvoice"><Icon name="plus" :size="14" /> Generate invoice</button></div>
                <div v-if="!d.invoices.length" class="empty"><b>No invoices yet</b></div>
                <div v-else class="table-wrap">
                    <table class="t">
                        <thead><tr><th>Invoice</th><th>Sent</th><th class="num">Total</th><th class="num">Paid</th><th class="num">Balance</th><th></th></tr></thead>
                        <tbody>
                            <tr v-for="i in d.invoices" :key="i.id">
                                <td><b>{{ i.number }}</b><div class="sub">{{ date(i.issue_date) }}{{ i.period ? ' · ' + i.period : '' }}</div></td>
                                <td><Badge v-if="i.whatsapp_at" tone="green">WhatsApp</Badge> <Badge v-if="i.emailed_at" tone="blue">Email</Badge><span v-if="!i.whatsapp_at && !i.emailed_at" class="faint">Not sent</span></td>
                                <td class="num">{{ m(i.subtotal) }}</td><td class="num green">{{ m(i.paid) }}</td><td class="num strong">{{ m(i.balance) }}</td>
                                <td class="actions"><InvoiceActions :invoice="i" @changed="load"><button class="btn btn-sm btn-icon btn-danger" title="Delete" @click="delInvoice(i)"><Icon name="trash" :size="13" /></button></InvoiceActions></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- PROFIT SPLIT -->
        <div v-if="tab === 'split' && closed" class="card">
            <div class="card-head"><h3>Profit split · closed {{ date(p.closed_at) }}</h3><span class="muted small fig"><template v-if="isUsd">{{ usd(s.billed) }} → {{ rs(p.final_revenue) }} ({{ rateText(p.final_rate) }}) − {{ rs(p.final_expenses) }} = <b>{{ rs(p.final_profit) }}</b></template><template v-else>{{ rs(p.final_revenue) }} − {{ rs(p.final_expenses) }} = <b>{{ rs(p.final_profit) }}</b></template></span></div>
            <div class="table-wrap">
                <table class="t">
                    <thead><tr><th>Who</th><th class="num">Share</th><th class="num">Amount</th><th class="num">Paid</th><th class="num">Remaining</th><th>Status</th></tr></thead>
                    <tbody>
                        <tr v-for="x in d.shares" :key="x.id">
                            <td><b>{{ x.party === 'company' ? 'Company' : x.partner?.name }}</b></td>
                            <td class="num">{{ x.percent }}%</td>
                            <td class="num strong">{{ rs(x.amount) }}</td>
                            <td class="num">{{ x.party === 'company' ? '—' : rs(x.paid_amount) }}</td>
                            <td class="num" :class="{ red: x.party !== 'company' && x.amount - x.paid_amount < 0 }">{{ x.party === 'company' ? '—' : rs(x.amount - x.paid_amount) }}</td>
                            <td>
                                <Badge v-if="x.party === 'company'" tone="dark">Company account</Badge>
                                <router-link v-else :to="`/partners/${x.partner_id}`"><Badge :tone="shareStatus(x)[1]">{{ shareStatus(x)[0] }}</Badge></router-link>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div v-if="advanced" class="card-pad muted small" style="border-top: 1px solid var(--line-soft)">Advances of <b class="fig">{{ rs(advanced) }}</b> were taken before closing and are counted in "Paid".</div>
        </div>

        <!-- MODALS -->
        <Modal v-if="itemForm" :title="itemForm.id ? 'Edit item' : itemForm.is_addon ? 'Add an add-on' : 'Add item'" @close="itemForm = null">
            <form id="item-form" @submit.prevent="saveItem"><ItemFields v-model="itemForm" :currency="cur" /></form>
            <template #footer><button class="btn" @click="itemForm = null">Cancel</button><button class="btn btn-primary" form="item-form" :disabled="busy">Save item</button></template>
        </Modal>

        <Modal v-if="payForm" :title="payForm.id ? 'Edit payment' : 'Record payment'" @close="payForm = null">
            <form id="pay-form" class="form-grid" @submit.prevent="savePayment">
                <div class="field"><label>{{ isUsd ? 'Amount paid (USD)' : 'Amount (Rs)' }}</label><input v-model="payForm.amount" type="number" min="0" step="any" class="input" required autofocus /><p v-if="!payForm.id && s.balance > 0" class="hint">Balance {{ m(s.balance) }}</p></div>
                <div v-if="isUsd" class="field"><label>Rupees received (Rs)</label><input v-model="payForm.pkr_amount" type="number" min="0" step="any" class="input" placeholder="e.g. 142000" /><p class="hint">{{ payRate ? rateText(payRate) : 'Leave empty until the rupees arrive' }}</p></div>
                <div class="field"><label>Date</label><input v-model="payForm.paid_at" type="date" class="input" required /></div>
                <div class="field"><label>Method</label><select v-model="payForm.method" class="select"><option v-for="(l, k) in METHODS" :key="k" :value="k">{{ l }}</option></select></div>
                <div class="field"><label>Label on invoice</label><input v-model="payForm.label" class="input" placeholder="Advance paid" /></div>
                <div class="field"><label>Reference</label><input v-model="payForm.reference" class="input" placeholder="Transaction ID" /></div>
                <div class="field span-2"><label>Receipt (optional)</label><input type="file" class="input" accept="image/*,.pdf" @change="file = $event.target.files[0]" /><p v-if="payForm.has_receipt" class="hint">A receipt is attached. Choosing a file replaces it.</p></div>
            </form>
            <template #footer><button class="btn" @click="payForm = null">Cancel</button><button class="btn btn-primary" form="pay-form" :disabled="busy">Save payment</button></template>
        </Modal>

        <ExpenseForm v-if="expForm" :project-id="p.id" :currency="cur" :expense="expForm.id ? expForm : null" @close="expForm = null" @saved="load" />

        <Modal v-if="advForm" title="Partner advance" @close="advForm = null">
            <form id="adv-form" class="form-grid" @submit.prevent="saveAdvance">
                <div class="field"><label>Partner</label>
                    <select v-model="advForm.partner_id" class="select" @change="pickAdvancePartner"><option v-for="x in room" :key="x.partner_id" :value="x.partner_id">{{ x.name }} · can take {{ rs(x.available) }}</option></select>
                </div>
                <div class="field"><label>Amount (Rs)</label><input v-model="advForm.amount" type="number" min="0" step="any" class="input" :max="roomOf(advForm.partner_id)?.available" required autofocus /><p class="hint">Up to {{ rs(roomOf(advForm.partner_id)?.available || 0) }}</p></div>
                <div class="field"><label>Date</label><input v-model="advForm.given_on" type="date" class="input" required /></div>
                <div class="field"><label>Method</label><select v-model="advForm.method" class="select"><option v-for="(l, k) in METHODS" :key="k" :value="k">{{ l }}</option></select></div>
                <div class="field span-2"><label>Note</label><input v-model="advForm.note" class="input" placeholder="Optional" /></div>
            </form>
            <template #footer><button class="btn" @click="advForm = null">Cancel</button><button class="btn btn-primary" form="adv-form" :disabled="busy">Give advance</button></template>
        </Modal>

        <Modal v-if="inv" title="Generate invoice" wide @close="inv = null">
            <form id="inv-form" class="grid g2" @submit.prevent="createInvoice">
                <div class="stack">
                    <div v-if="p.type === 'monthly'" class="field"><label>Billing month</label><input v-model="inv.period" type="month" class="input" required /></div>
                    <div class="form-grid">
                        <div class="field"><label>Issue date</label><input v-model="inv.issue_date" type="date" class="input" required /></div>
                        <div class="field"><label>Payment terms</label><input v-model="inv.payment_terms" class="input" list="terms" required /><datalist id="terms"><option>Balance on delivery</option><option>Due on receipt</option><option>Due in 7 days</option><option>Due in 15 days</option></datalist></div>
                    </div>
                    <div class="field"><label>Note</label><textarea v-model="inv.note" class="textarea"></textarea></div>
                    <div class="field"><label>Payment record</label><textarea v-model="inv.payment_record" class="textarea"></textarea></div>
                </div>
                <div>
                    <div class="lbl">Preview</div>
                    <div class="card">
                        <table class="t">
                            <tbody>
                                <tr v-for="l in inv.snap.lines" :key="l.no"><td>{{ l.name }}</td><td class="num" :class="{ red: l.pending }">{{ l.amount_text }}</td></tr>
                                <tr><td class="muted">Subtotal</td><td class="num strong">{{ m(inv.snap.subtotal) }}</td></tr>
                                <tr v-for="(x, k) in inv.snap.payments" :key="k"><td class="muted">{{ x.label }}</td><td class="num green">− {{ fmt(x.amount) }}</td></tr>
                            </tbody>
                            <tfoot><tr><td>Balance due</td><td class="num">{{ m(inv.snap.balance) }}</td></tr></tfoot>
                        </table>
                    </div>
                    <p v-if="inv.snap.has_pending" class="hint">{{ inv.snap.pending_sub }} will be added on delivery.</p>
                </div>
            </form>
            <template #footer><button class="btn" @click="inv = null">Cancel</button><button class="btn btn-primary" form="inv-form" :disabled="busy">Create invoice</button></template>
        </Modal>

        <Modal v-if="closing" title="Close project" @close="closing = false">
            <div v-if="s.blockers.length" class="alert red"><Icon name="alert" :size="15" /><div>Cannot be closed yet:<ul><li v-for="b in s.blockers" :key="b">{{ b }}</li></ul></div></div>
            <template v-else>
                <div class="card"><table class="t"><thead><tr><th>Who</th><th class="num">Share</th><th class="num">Amount</th><th v-if="advanced" class="num">Advance taken</th><th v-if="advanced" class="num">Left to pay</th></tr></thead><tbody>
                    <tr v-for="x in d.split_preview" :key="x.label">
                        <td><b>{{ x.label }}</b></td><td class="num">{{ x.percent }}%</td><td class="num strong">{{ rs(x.amount) }}</td>
                        <template v-if="advanced"><td class="num">{{ x.partner_id ? rs(room.find((r) => r.partner_id === x.partner_id)?.taken || 0) : '—' }}</td><td class="num">{{ x.partner_id ? rs(x.amount - (room.find((r) => r.partner_id === x.partner_id)?.taken || 0)) : '—' }}</td></template>
                    </tr>
                </tbody><tfoot><tr><td colspan="2"><template v-if="isUsd">Profit · {{ rs(pk.received) }} − {{ rs(pk.expenses) }}</template><template v-else>Profit · {{ rs(s.billed) }} − {{ rs(s.expenses) }}</template></td><td class="num">{{ rs(isUsd ? pk.profit : s.profit) }}</td><td v-if="advanced" colspan="2"></td></tr></tfoot></table></div>
            </template>
            <template #footer><button class="btn" @click="closing = false">Cancel</button><button class="btn btn-dark" :disabled="busy || s.blockers.length" @click="closeProject"><Icon name="lock" :size="14" /> Close project</button></template>
        </Modal>
    </template>
</template>
