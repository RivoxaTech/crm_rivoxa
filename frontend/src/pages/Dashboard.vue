<script setup>
import { computed, onMounted, ref } from 'vue';
import Icon from '../components/Icon.vue';
import Badge from '../components/Badge.vue';
import BarChart from '../components/BarChart.vue';
import LineChart from '../components/LineChart.vue';
import Donut from '../components/Donut.vue';
import { api } from '../api';
import { PALETTE, date, daysText, fmt, fmtDec, money, rs, stateTone, usd } from '../utils';

const d = ref(null);
onMounted(async () => (d.value = (await api.get('/dashboard')).data));

const labels = computed(() => d.value.months.map((m) => m.label));
const series = computed(() => [
    { name: 'Received', color: '#141414', values: d.value.months.map((m) => m.income) },
    { name: 'Expenses', color: '#e3161e', values: d.value.months.map((m) => m.expenses) },
]);
const expenseDonut = computed(() => d.value.expense_kinds.map((k, i) => ({ label: k.category.charAt(0).toUpperCase() + k.category.slice(1), value: k.total, color: PALETTE[i % PALETTE.length] })));
const delta = computed(() => {
    const { received_month: a, received_prev: b } = d.value.kpi;
    if (!b) return a ? 'First payments this month' : 'No payments yet';
    const p = Math.round(((a - b) / b) * 100);

    return `${p >= 0 ? '+' : ''}${p}% vs last month`;
});
const today = new Date().toLocaleDateString('en-GB', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
</script>

<template>
    <div class="page-head">
        <div><h1>Dashboard</h1><p class="sub">{{ today }}</p></div>
        <div class="row"><router-link to="/projects" class="btn btn-primary"><Icon name="plus" :size="15" /> New project</router-link></div>
    </div>

    <div v-if="!d" class="empty">Loading…</div>
    <template v-else>
        <div class="kpis">
            <div class="card kpi"><div class="l"><Icon name="coins" :size="14" /> Company revenue</div><div class="v">{{ rs(d.kpi.company_revenue) }}</div><div class="s">{{ rs(d.kpi.company_share) }} share{{ d.kpi.general_expenses ? ' − ' + rs(d.kpi.general_expenses) + ' expenses' : '' }}</div></div>
            <div class="card kpi"><div class="l"><Icon name="check" :size="14" /> Profit earned</div><div class="v">{{ rs(d.kpi.profit_realized) }}</div><div class="s">Partners {{ rs(d.kpi.partners_profit) }}</div></div>
            <div class="card kpi"><div class="l"><Icon name="coins" :size="14" /> Received</div><div class="v">{{ rs(d.kpi.revenue_total) }}</div><div class="s">{{ rs(d.kpi.received_month) }} this month · {{ delta }}</div></div>
            <div class="card kpi"><div class="l"><Icon name="alert" :size="14" /> Outstanding</div><div class="v">{{ rs(d.kpi.outstanding) }}</div><div class="s">{{ d.kpi.active_projects }} active</div></div>
            <div class="card kpi dark"><div class="l"><Icon name="wallet" :size="14" /> Company account</div><div class="v">{{ rs(d.kpi.company_balance) }}</div><div class="s">Owes partners {{ rs(d.kpi.owed_partners) }}</div></div>
        </div>

        <!-- dollars, for information only: the rupee figures above already include what these projects brought in -->
        <div v-if="d.usd.has" class="card usdbar">
            <Badge tone="amber">USD projects</Badge>
            <div class="it"><span>Billed</span><b>{{ usd(d.usd.billed) }}</b></div>
            <div class="it"><span>Received</span><b>{{ usd(d.usd.received_usd) }} <span class="muted">→</span> {{ rs(d.usd.received_pkr) }}</b></div>
            <div class="it"><span>Outstanding</span><b>{{ usd(d.usd.outstanding) }}</b></div>
            <div v-if="d.usd.rate" class="it"><span>Avg rate</span><b>Rs {{ fmtDec(d.usd.rate) }}</b></div>
            <Badge v-if="d.usd.awaiting_pkr" tone="red">{{ d.usd.awaiting_pkr }} awaiting rupees</Badge>
        </div>

        <div class="grid g-2-1 mt">
            <div class="card">
                <div class="card-head"><h3>Money in vs out · 12 months</h3><div class="legend"><span v-for="s in series" :key="s.name"><i :style="{ background: s.color }"></i>{{ s.name }}</span></div></div>
                <div class="card-pad"><BarChart :labels="labels" :series="series" :height="210" /></div>
            </div>
            <div class="card">
                <div class="card-head"><h3>Expenses by category</h3></div>
                <div class="card-pad"><Donut v-if="expenseDonut.length" :items="expenseDonut" :size="130" caption="spent" /><div v-else class="empty">No expenses yet</div></div>
            </div>
        </div>

        <div class="grid g2 mt">
            <div class="card">
                <div class="card-head"><h3>Profit from closed projects</h3></div>
                <div class="card-pad"><LineChart :labels="labels" :values="d.months.map((m) => m.profit)" :height="190" /></div>
            </div>
            <div class="card">
                <div class="card-head"><h3>Renewals</h3><router-link to="/renewals" class="btn btn-sm btn-ghost">View all</router-link></div>
                <div v-if="!d.renewals.length" class="empty"><b>All clear</b></div>
                <div v-else class="table-wrap">
                    <table class="t"><tbody>
                        <tr v-for="r in d.renewals.slice(0, 6)" :key="r.id" class="click" @click="$router.push(`/clients/${r.client_id}`)">
                            <td><b>{{ r.name }}</b><div class="sub">{{ r.client.name }} · {{ r.kind }}</div></td>
                            <td class="num"><Badge :tone="stateTone(r.state)">{{ daysText(r.days_left) }}</Badge><div class="sub">{{ date(r.expires_on) }}</div></td>
                        </tr>
                    </tbody></table>
                </div>
            </div>
        </div>

        <div class="grid g2 mt">
            <div class="card">
                <div class="card-head"><h3>Clients who owe us</h3></div>
                <div v-if="!d.top_balances.length" class="empty"><b>Nothing outstanding</b></div>
                <div v-else class="table-wrap">
                    <table class="t"><tbody>
                        <tr v-for="p in d.top_balances" :key="p.id" class="click" @click="$router.push(`/projects/${p.id}`)">
                            <td><b>{{ p.client }}</b> <Badge v-if="p.currency === 'USD'" tone="amber">USD</Badge><div class="sub">{{ p.title }}</div></td>
                            <td style="width: 26%"><div class="bar"><i :style="{ width: Math.min(100, (p.paid / p.billed) * 100 || 0) + '%' }"></i></div><div class="sub">{{ Math.round((p.paid / p.billed) * 100) || 0 }}% paid</div></td>
                            <td class="num strong">{{ money(p.balance, p.currency) }}</td>
                        </tr>
                    </tbody></table>
                </div>
            </div>
            <div class="card">
                <div class="card-head"><h3>Recent payments</h3></div>
                <div v-if="!d.recent_payments.length" class="empty"><b>No payments yet</b></div>
                <div v-else class="table-wrap">
                    <table class="t"><tbody>
                        <tr v-for="p in d.recent_payments" :key="p.id" class="click" @click="$router.push(`/projects/${p.project_id}`)">
                            <td><b>{{ p.client }}</b><div class="sub">{{ p.project }}</div></td>
                            <td class="sub">{{ date(p.paid_at) }}</td>
                            <td class="num strong green">+ {{ p.currency === 'USD' ? usd(p.amount) : fmt(p.amount) }}<div v-if="p.currency === 'USD'" class="sub">{{ p.pkr_amount ? rs(p.pkr_amount) : 'rupees pending' }}</div></td>
                        </tr>
                    </tbody></table>
                </div>
            </div>
        </div>
    </template>
</template>
