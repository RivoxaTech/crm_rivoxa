<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import Icon from '../components/Icon.vue';
import Badge from '../components/Badge.vue';
import Modal from '../components/Modal.vue';
import { api, errMsg } from '../api';
import { askConfirm, toast } from '../store';
import { date, daysText, stateTone } from '../utils';

const router = useRouter();
const list = ref(null);
const filter = ref('all');
const renew = ref(null);
const edit = ref(null);
const load = async () => (list.value = (await api.get('/renewals')).data);
onMounted(load);

const shown = computed(() => list.value.filter((s) => filter.value === 'all' || (filter.value === 'attention' ? ['expired', 'soon'].includes(s.state) : s.state === filter.value)));
const openRenew = (s) => (renew.value = { s, years: 1, bill: !!s.renewal_price, price: s.renewal_price ?? '', cost: s.renewal_cost ?? '' });

async function doRenew() {
    const { s, ...body } = renew.value;
    try {
        const { data } = await api.post(`/renewals/${s.id}/renew`, { ...body, price: body.price || null, cost: body.cost || null });
        toast('Renewed');
        renew.value = null;
        data.project_id ? router.push(`/projects/${data.project_id}`) : load();
    } catch (e) {
        toast(errMsg(e), 'error');
    }
}
async function saveEdit() {
    const f = edit.value;
    const body = { kind: f.kind, name: f.name, provider: f.provider || null, purchased_on: f.purchased_on || null, expires_on: f.expires_on || null, renewal_price: f.renewal_price || null, renewal_cost: f.renewal_cost || null, notes: f.notes || null };
    try {
        await api.put(`/renewals/${f.id}`, body);
        edit.value = null;
        toast('Saved');
        load();
    } catch (e) {
        toast(errMsg(e), 'error');
    }
}
async function remove(s) {
    if (await askConfirm({ title: 'Remove record', message: `Remove ${s.name}?`, ok: 'Remove', danger: true })) {
        await api.delete(`/renewals/${s.id}`);
        load();
    }
}
</script>

<template>
    <div class="page-head"><div><h1>Domains &amp; hosting</h1></div></div>
    <div class="card">
        <div class="card-head"><div class="chips"><button v-for="(l, k) in { all: 'All', attention: 'Needs attention', expired: 'Expired', ok: 'Healthy' }" :key="k" class="chip" :class="{ on: filter === k }" @click="filter = k">{{ l }}</button></div></div>
        <div v-if="!list" class="empty">Loading…</div>
        <div v-else-if="!shown.length" class="empty"><b>Nothing here</b></div>
        <div v-else class="table-wrap">
            <table class="t">
                <thead><tr><th>Name</th><th>Client</th><th>Project</th><th>Provider</th><th>Purchased</th><th>Expires</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="s in shown" :key="s.id">
                        <td><b>{{ s.name }}</b><div class="sub">{{ s.kind === 'domain' ? 'Domain' : s.kind === 'hosting' ? 'Hosting' : 'Other' }}</div></td>
                        <td><router-link :to="`/clients/${s.client_id}`"><b>{{ s.client.name }}</b></router-link></td>
                        <td><router-link v-if="s.project" :to="`/projects/${s.project_id}`">{{ s.project.title }}</router-link><span v-else class="faint">—</span></td>
                        <td>{{ s.provider || '—' }}</td><td>{{ date(s.purchased_on) }}</td>
                        <td>{{ date(s.expires_on) }}<div><Badge :tone="stateTone(s.state)">{{ daysText(s.days_left) }}</Badge></div></td>
                        <td class="actions"><button class="btn btn-sm btn-icon" @click="edit = { ...s, provider: s.provider || '', purchased_on: s.purchased_on || '', expires_on: s.expires_on || '', renewal_price: s.renewal_price ?? '', renewal_cost: s.renewal_cost ?? '', notes: s.notes || '' }"><Icon name="edit" :size="13" /></button> <button class="btn btn-sm" @click="openRenew(s)"><Icon name="refresh" :size="14" /> Renew</button> <button class="btn btn-sm btn-icon btn-danger" @click="remove(s)"><Icon name="trash" :size="14" /></button></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <Modal v-if="edit" title="Edit record" @close="edit = null">
        <form id="edit-form" class="form-grid" @submit.prevent="saveEdit">
            <div class="field"><label>Type</label><select v-model="edit.kind" class="select"><option value="domain">Domain</option><option value="hosting">Hosting</option><option value="other">Other</option></select></div>
            <div class="field"><label>Name</label><input v-model="edit.name" class="input" required /></div>
            <div class="field"><label>Provider</label><input v-model="edit.provider" class="input" /></div>
            <div class="field"><label>Purchased on</label><input v-model="edit.purchased_on" type="date" class="input" /></div>
            <div class="field"><label>Expires on</label><input v-model="edit.expires_on" type="date" class="input" /></div>
            <div class="field"><label>Renewal price we charge (Rs)</label><input v-model="edit.renewal_price" type="number" min="0" step="any" class="input" /></div>
            <div class="field"><label>Renewal cost to us (Rs)</label><input v-model="edit.renewal_cost" type="number" min="0" step="any" class="input" /></div>
            <div class="field span-2"><label>Notes</label><input v-model="edit.notes" class="input" /></div>
        </form>
        <template #footer><button class="btn" @click="edit = null">Cancel</button><button class="btn btn-primary" form="edit-form">Save</button></template>
    </Modal>

    <Modal v-if="renew" :title="`Renew ${renew.s.name}`" @close="renew = null">
        <form id="renew-form" class="form-grid" @submit.prevent="doRenew">
            <div class="field span-2"><label>Renew for</label><select v-model="renew.years" class="select"><option v-for="y in 5" :key="y" :value="y">{{ y }} year{{ y > 1 ? 's' : '' }}</option></select><p class="hint">Currently expires {{ date(renew.s.expires_on) }}</p></div>
            <label class="check span-2"><input v-model="renew.bill" type="checkbox" /> Also create a project and invoice for this renewal</label>
            <template v-if="renew.bill">
                <div class="field"><label>Price we charge (Rs)</label><input v-model="renew.price" type="number" min="0" step="any" class="input" required /></div>
                <div class="field"><label>Our cost (Rs)</label><input v-model="renew.cost" type="number" min="0" step="any" class="input" /></div>
            </template>
        </form>
        <template #footer><button class="btn" @click="renew = null">Cancel</button><button class="btn btn-primary" form="renew-form">Renew</button></template>
    </Modal>
</template>
