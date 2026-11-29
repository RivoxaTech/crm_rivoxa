<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import Icon from '../components/Icon.vue';
import Badge from '../components/Badge.vue';
import ClientForm from '../components/ClientForm.vue';
import { api, errMsg } from '../api';
import { askConfirm, toast } from '../store';
import { both, date, money, rs, usd } from '../utils';

const route = useRoute();
const router = useRouter();
const d = ref(null);
const edit = ref(false);
const load = async () => (d.value = (await api.get(`/clients/${route.params.id}`)).data);
onMounted(load);

// rupee projects add up in rupees; dollar projects stay in dollars, next to the rupees received for them
const totals = computed(() => d.value.totals);
const hasPkr = computed(() => d.value.projects.some((p) => p.currency !== 'USD') || !totals.value.usd.projects);

async function remove() {
    if (!(await askConfirm({ title: 'Delete client', message: `Delete ${d.value.client.name}? This cannot be undone.`, ok: 'Delete', danger: true }))) return;
    try {
        await api.delete(`/clients/${d.value.client.id}`);
        router.push('/clients');
    } catch (e) {
        toast(errMsg(e), 'error');
    }
}
</script>

<template>
    <div v-if="!d" class="empty">Loading…</div>
    <template v-else>
        <router-link to="/clients" class="back"><Icon name="back" :size="16" /> Clients</router-link>
        <div class="page-head">
            <div><h1>{{ d.client.name }}</h1><p class="sub">{{ d.client.contact_person || 'Client' }}</p></div>
            <div class="row">
                <button class="btn" @click="edit = true"><Icon name="edit" :size="15" /> Edit</button>
                <button class="btn btn-danger" @click="remove"><Icon name="trash" :size="15" /></button>
                <button class="btn btn-primary" @click="router.push(`/projects/new?client=${d.client.id}`)"><Icon name="plus" :size="16" /> New project</button>
            </div>
        </div>

        <div class="grid g-2-1">
            <div class="card">
                <div class="summary centered" style="grid-template-columns: repeat(3, minmax(0, 1fr))">
                    <div><div class="l">Total billed</div><div v-if="hasPkr" class="v">{{ rs(totals.billed) }}</div><div v-if="totals.usd.projects" class="v">{{ usd(totals.usd.billed) }}</div></div>
                    <div><div class="l">Paid so far</div><div v-if="hasPkr" class="v green">{{ rs(totals.paid) }}</div><div v-if="totals.usd.projects" class="v green">{{ both(totals.usd.paid, totals.usd.received_pkr) }}</div></div>
                    <div><div class="l">Balance (active)</div><div v-if="hasPkr" class="v" :class="{ red: totals.balance > 0 }">{{ rs(totals.balance) }}</div><div v-if="totals.usd.projects" class="v" :class="{ red: totals.usd.balance > 0 }">{{ usd(totals.usd.balance) }}</div></div>
                </div>
            </div>
            <div class="card card-pad">
                <dl class="dl" style="margin: 0">
                    <dt>Phone</dt><dd>{{ d.client.phone || '—' }}</dd>
                    <dt>WhatsApp</dt><dd>{{ d.client.whatsapp || d.client.phone || '—' }}</dd>
                    <dt>Email</dt><dd>{{ d.client.email || '—' }}</dd>
                    <dt>Address</dt><dd>{{ d.client.address || '—' }}</dd>
                    <template v-if="d.client.notes"><dt>Notes</dt><dd>{{ d.client.notes }}</dd></template>
                </dl>
            </div>
        </div>

        <div class="card mt">
            <div class="card-head"><h3>Projects</h3></div>
            <div v-if="!d.projects.length" class="empty"><b>No projects yet</b>Create the first quotation for this client.</div>
            <div v-else class="table-wrap">
                <table class="t">
                    <thead><tr><th>Project</th><th>Status</th><th class="num">Billed</th><th class="num">Paid</th><th class="num">Balance</th></tr></thead>
                    <tbody>
                        <tr v-for="p in d.projects" :key="p.id" class="click" @click="router.push(`/projects/${p.id}`)">
                            <td><b>{{ p.title }}</b><div class="sub">{{ p.type === 'monthly' ? 'Monthly' : 'One-time' }} · {{ date(p.start_date) }}</div></td>
                            <td><Badge :tone="p.status === 'closed' ? 'dark' : 'green'">{{ p.status === 'closed' ? 'Closed' : 'Active' }}</Badge></td>
                            <td class="num">{{ money(p.billed, p.currency) }}</td><td class="num green">{{ p.currency === 'USD' && p.paid_pkr ? both(p.paid, p.paid_pkr) : money(p.paid, p.currency) }}<div v-if="p.currency === 'USD' && p.paid && !p.paid_pkr" class="sub">rupees pending</div></td><td class="num strong">{{ money(p.balance, p.currency) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <ClientForm v-if="edit" :client="d.client" @close="edit = false" @saved="load" />
    </template>
</template>
