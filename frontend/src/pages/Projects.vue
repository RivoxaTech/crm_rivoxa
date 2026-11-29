<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import Icon from '../components/Icon.vue';
import Badge from '../components/Badge.vue';
import { api } from '../api';
import { date, money, rs } from '../utils';

const router = useRouter();
const list = ref(null);
const q = ref('');
const status = ref('active');
onMounted(async () => (list.value = (await api.get('/projects')).data));

const shown = computed(() => (list.value || []).filter((p) => (status.value === 'all' || p.status === status.value) && (!q.value || `${p.title} ${p.client.name}`.toLowerCase().includes(q.value.toLowerCase()))));
const count = (s) => (list.value || []).filter((p) => p.status === s).length;
</script>

<template>
    <div class="page-head">
        <div><h1>Projects</h1></div>
        <button class="btn btn-primary" @click="router.push('/projects/new')"><Icon name="plus" :size="15" /> New project</button>
    </div>

    <div class="card">
        <div class="card-head">
            <div class="chips">
                <button class="chip" :class="{ on: status === 'active' }" @click="status = 'active'">Active · {{ count('active') }}</button>
                <button class="chip" :class="{ on: status === 'closed' }" @click="status = 'closed'">Closed · {{ count('closed') }}</button>
                <button class="chip" :class="{ on: status === 'all' }" @click="status = 'all'">All</button>
            </div>
            <div class="search" style="width: 250px"><Icon name="search" :size="15" /><input v-model="q" class="input" placeholder="Search…" /></div>
        </div>
        <div v-if="!list" class="empty">Loading…</div>
        <div v-else-if="!shown.length" class="empty"><b>No projects here</b></div>
        <div v-else class="table-wrap">
            <table class="t">
                <thead><tr><th>Project</th><th>Status</th><th class="num">Billed</th><th class="num">Paid</th><th class="num">Balance</th><th class="num">Profit</th></tr></thead>
                <tbody>
                    <tr v-for="p in shown" :key="p.id" class="click" @click="router.push(`/projects/${p.id}`)">
                        <td><b>{{ p.client.name }}</b> <Badge v-if="p.currency === 'USD'" tone="amber">USD</Badge><div class="sub">{{ p.title }} · {{ date(p.start_date) }}</div></td>
                        <td><Badge :tone="p.status === 'closed' ? 'dark' : 'green'">{{ p.status === 'closed' ? 'Closed' : 'Active' }}</Badge></td>
                        <td class="num">{{ money(p.billed, p.currency) }}</td>
                        <td class="num green">{{ money(p.paid, p.currency) }}<div v-if="p.currency === 'USD' && p.paid" class="sub">{{ p.paid_pkr ? rs(p.paid_pkr) : 'pending' }}</div></td>
                        <td class="num strong" :class="{ red: p.balance > 0 }">{{ money(p.balance, p.currency) }}</td>
                        <td class="num">{{ p.status === 'closed' ? rs(p.final_profit) : p.currency === 'USD' ? '—' : rs((p.billed || 0) - (p.expenses_total || 0)) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
