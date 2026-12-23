<!-- 경영분석 판 ( 12-23 ) — 판매현황( kind=sales · 15001 ) · 구매현황( kind=purchase · 15002 ) 공통
     - 계산 = 서버 BiStatusService ( 판매 = 출하 완료 · 출하 수량 × 출하 단가 / 구매 = 입고 완료 · 합격 수량 × 발주 단가 )
     - 위 : 기간( 빠른 고르기 · 직접 ) · 일별 / 월별 ( 일별은 93일까지 — 넘으면 월별 ) · 거래처 · 품목 검색( Enter )
     - 1줄 : 숫자 카드 4개 ( 금액 · 건수는 지난 기간 대비 — 아이콘 + 글자 )
     - 2줄 : 기간별 추이 막대 ( 마우스를 올리면 금액 · 건수 )
     - 3줄 : 거래처 · 품목 TOP 10 ( 가로 막대 + 비율 · 10위 밖은 「기타」 ) — 줄을 누르면 그 거래처 / 품목만 ( 다시 누르면 풀림 )
     - 4줄 : 상세 표 ( 거래처별 / 품목별 · 전부 ) + 엑셀 -->
<template>
    <div class="bi flex flex-col flex-1 min-h-0 overflow-auto -m-1 p-4 rounded-xl text-gray-800 antialiased">
        <!-- 조회 조건 -->
        <div class="bi-filter sticky -top-4 z-20 -mx-4 -mt-4 px-4 pt-4 pb-3 mb-1 flex flex-wrap items-center gap-2 shrink-0">
            <div class="inline-flex p-0.5 rounded-lg bg-white shadow-sm">
                <button v-for="p in PRESETS" :key="p.key" type="button" class="px-3 h-8 rounded-md text-sm cursor-pointer"
                    :class="preset === p.key ? 'bg-blue-600 text-white font-semibold' : 'text-gray-600 hover:bg-gray-100'" @click="applyPreset(p.key)">{{ p.label }}</button>
            </div>
            <BaseDatePicker v-model="search.from" class="w-36" @update:model-value="preset = ''" />
            <span class="text-gray-400">~</span>
            <BaseDatePicker v-model="search.to" class="w-36" @update:model-value="preset = ''" />
            <div class="inline-flex p-0.5 rounded-lg bg-white shadow-sm ml-1">
                <button v-for="u in UNITS" :key="u.value" type="button" class="px-3 h-8 rounded-md text-sm"
                    :class="[unitShown === u.value ? 'bg-blue-600 text-white font-semibold' : 'text-gray-600 hover:bg-gray-100', u.value === 'DAY' && !dayOk ? 'opacity-40 cursor-not-allowed' : 'cursor-pointer']"
                    :disabled="u.value === 'DAY' && !dayOk" :title="u.value === 'DAY' && !dayOk ? '일별은 93일까지 볼 수 있습니다' : ''" @click="search.unit = u.value">{{ u.label }}</button>
            </div>
            <BaseSelect v-model="search.partner_idx" :options="partnerOptions" class="w-48" />
            <BaseInput v-model="kw.keyword" class="w-48" :placeholder="'품번 · 품명 ( Enter )'" @keyup.enter="applyKw" />
            <!-- 구매 : 규격 · 재질 따로 ( 12-23 ) -->
            <template v-if="conf.itemDetail">
                <BaseInput v-model="kw.spec" class="w-36" :placeholder="'규격 ( Enter )'" @keyup.enter="applyKw" />
                <BaseInput v-model="kw.material" class="w-36" :placeholder="'재질 ( Enter )'" @keyup.enter="applyKw" />
            </template>
            <span class="flex-1"></span>
            <span class="inline-flex items-center gap-1 text-xs text-gray-500" :title="conf.basis"><InformationCircleIcon class="w-4 h-4" />{{ conf.basis }}</span>
            <ArrowPathIcon v-if="loading" class="w-4 h-4 text-gray-400 animate-spin" />
        </div>

        <!-- 1줄 : 숫자 카드 ( 12-23 배치 — 기간은 카드 위 한 줄 · 카드 = 이름 | 증감 배지 / 큰 숫자 / 지난 기간 값 ) -->
        <p class="mb-2 flex flex-wrap items-center gap-x-3 gap-y-0.5 text-xs text-gray-500 tabular-nums shrink-0">
            <span>조회 기간 <b class="font-semibold text-gray-700">{{ rangeText }}</b></span>
            <span v-if="data.prev" class="text-gray-300">|</span>
            <span v-if="data.prev">비교 기간 <b class="font-semibold text-gray-700">{{ prevRangeText }}</b> <span class="text-gray-400">( 바로 앞 같은 길이 )</span></span>
        </p>
        <div class="grid grid-cols-4 gap-4 mb-4 shrink-0">
            <div v-for="c in cards" :key="c.key" class="bi-card !py-3.5 flex flex-col gap-1.5 min-h-[118px]">
                <div class="flex items-center gap-2">
                    <span class="bi-title flex-1 min-w-0 truncate" :title="c.label">{{ c.label }}</span>
                    <span v-if="c.diff !== null" class="shrink-0 inline-flex items-center gap-0.5 px-2 py-0.5 rounded-full text-xs font-semibold tabular-nums" :class="diffClass(c)">
                        <component :is="c.diff > 0 ? ArrowUpIcon : c.diff < 0 ? ArrowDownIcon : MinusIcon" class="w-3.5 h-3.5" />{{ Math.abs(c.diff).toFixed(1) }}%
                        <span class="font-normal">{{ c.diff > 0 ? '늘어남' : c.diff < 0 ? '줄어듦' : '같음' }}</span>
                    </span>
                </div>
                <p class="text-[28px] leading-tight font-bold tabular-nums tracking-tight whitespace-nowrap overflow-hidden text-ellipsis" :style="{ color: c.accent ? C.blue : undefined }" :title="`${fmt(c.value)}${c.unit}`">
                    {{ fmt(c.value) }}<span class="ml-1 text-sm font-medium text-gray-400">{{ c.unit }}</span>
                </p>
                <p class="mt-auto text-xs tabular-nums text-gray-500 truncate">
                    지난 기간 <span class="font-semibold text-gray-600">{{ fmt(c.prev) }}{{ c.unit }}</span>
                    <span v-if="c.diff === null && c.value" class="text-gray-400"> · 비교할 값 없음</span>
                </p>
            </div>
        </div>

        <!-- 2줄 : 추이 -->
        <div class="bi-card h-[280px] flex flex-col mb-4 shrink-0">
            <div class="flex items-baseline gap-2">
                <span class="bi-title">{{ conf.amountLabel }} 추이</span>
                <span class="text-xs text-gray-400">원 · {{ unitShown === 'DAY' ? '일별' : '월별' }} · {{ rangeText }}</span>
                <span v-if="unitShown !== search.unit" class="text-xs text-amber-700">93일이 넘어 월별로 보여 줍니다</span>
            </div>
            <div class="relative flex-1 min-h-0 mt-2">
                <Bar :data="trendData" :options="trendOptions" />
            </div>
        </div>

        <!-- 3줄 : TOP 10 -->
        <div class="grid grid-cols-2 gap-4 mb-4 shrink-0">
            <div v-for="r in rankCards" :key="r.key" class="bi-card h-[360px] flex flex-col">
                <div class="flex items-baseline gap-2">
                    <span class="bi-title">{{ r.title }} TOP {{ TOP_N }}</span>
                    <span class="text-xs text-gray-400">{{ r.hint }}</span>
                    <span class="flex-1"></span>
                    <span class="text-xs text-gray-400">{{ fmt(r.total) }}{{ r.countUnit }}</span>
                </div>
                <div v-if="!r.rows.length" class="flex-1 flex items-center justify-center text-sm text-gray-400">이 기간에 {{ conf.docWord }} 내역이 없습니다.</div>
                <div v-else class="flex-1 min-h-0 overflow-auto mt-3 space-y-1">
                    <div v-for="(x, i) in r.rows" :key="x.key" class="grid grid-cols-[1.25rem_minmax(0,16rem)_minmax(5rem,1fr)_6.5rem_3rem] items-center gap-2 px-1.5 py-1 rounded-md text-xs"
                        :class="[x.other ? '' : 'cursor-pointer hover:bg-blue-50/60', x.picked ? 'bg-blue-50' : '']"
                        :title="x.other ? '' : `${x.label} — 누르면 이것만 봅니다`" @click="!x.other && r.pick(x)">
                        <span class="text-right tabular-nums text-gray-400">{{ x.other ? '' : i + 1 }}</span>
                        <span class="truncate" :class="x.other ? 'text-gray-500' : 'text-gray-700'">{{ x.label }}</span>
                        <div class="h-3 rounded-full bg-gray-100 overflow-hidden">
                            <i class="block h-full rounded-full" :style="{ width: `${x.width}%`, background: x.other ? '#cfd8e6' : C.blue }"></i>
                        </div>
                        <span class="text-right tabular-nums font-semibold">{{ fmt(x.amount) }}</span>
                        <span class="text-right tabular-nums text-gray-500">{{ x.pct }}%</span>
                    </div>
                </div>
            </div>
        </div>

        <!-- 4줄 : 상세 표 -->
        <div class="bi-card shrink-0 h-[440px] flex flex-col">
            <div class="flex items-center gap-1">
                <button v-for="t in TABS" :key="t.key" type="button" class="px-3 py-1.5 rounded-lg text-sm cursor-pointer"
                    :class="tab === t.key ? 'bg-blue-50 text-blue-700 font-semibold' : 'text-gray-500 hover:bg-gray-50'" @click="tab = t.key">{{ t.key === 'partner' ? `${conf.partnerWord}별` : t.label }}</button>
                <span class="ml-2 text-xs text-gray-400">{{ fmt(tableRows.length) }} 줄</span>
                <span class="flex-1"></span>
                <ExcelExportButton :rows="tableRows" :columns="exportColumns" :filename="`${conf.title}_${tab === 'partner' ? conf.partnerWord : '품목'}별_${search.from}_${search.to}`" />
            </div>
            <div class="flex-1 min-h-0 overflow-auto mt-3">
                <table class="w-full text-xs">
                    <thead class="text-gray-400 sticky top-0 bg-white z-[1]">
                        <tr>
                            <th v-for="c in tableCols" :key="c.name" class="px-2 py-1.5 font-medium whitespace-nowrap" :class="c.right ? 'text-right' : 'text-left'">{{ c.header }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="!tableRows.length"><td :colspan="tableCols.length" class="px-2 py-8 text-center text-gray-400">이 기간에 {{ conf.docWord }} 내역이 없습니다.</td></tr>
                        <tr v-for="r in tableRows" :key="r.key" class="border-t border-gray-100">
                            <td v-for="c in tableCols" :key="c.name" class="px-2 py-1.5 tabular-nums" :class="[c.right ? 'text-right' : 'text-left', c.bold ? 'font-semibold' : '', c.muted ? 'text-gray-500' : '']">{{ c.show ? c.show(r) : r[c.name] }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive, computed, watch, onMounted } from 'vue';
import { route } from 'ziggy-js';
import { Bar } from 'vue-chartjs';
import { Chart as ChartJS, BarController, BarElement, Tooltip, CategoryScale, LinearScale } from 'chart.js';
import { InformationCircleIcon, ArrowUpIcon, ArrowDownIcon, MinusIcon, ArrowPathIcon } from '@heroicons/vue/24/outline';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import ExcelExportButton from '@core/Components/Common/ExcelExportButton.vue';
import { fmtNum, itemLabel } from '@core/Utils/format';
import { COLORS, CHART } from '@core/Utils/colors';
import { useToast } from '@core/Composables/useToast';

ChartJS.register(BarController, BarElement, Tooltip, CategoryScale, LinearScale);

const props = defineProps({
    kind: { type: String, required: true },   // sales | purchase
});

const CONF = {
    sales: {
        title: '판매현황', amountLabel: '판매금액', docLabel: '출하 건수', partnerWord: '고객사', docWord: '판매',
        basis: '출하 완료 기준 · 출하 수량 × 출하 단가 · 날짜 = 출하일', route: 'bi.sales', upGood: true,
    },
    purchase: {
        title: '구매현황', amountLabel: '구매금액', docLabel: '입고 건수', partnerWord: '구매처', docWord: '구매',
        basis: '입고 완료 기준 · 합격 수량 × 발주 단가 · 날짜 = 입고일 ( 발주 없는 입고 제외 )', route: 'bi.purchase', upGood: false, itemDetail: true,
    },
};
const conf = computed(() => CONF[props.kind]);
const C = { blue: CHART.blue };
const TOP_N = 10;
const DAY_LIMIT = 93;
const { showFlash } = useToast();

// ---- 조회 조건 ----
const ymd = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
const PRESETS = [
    { key: 'month',  label: '이번 달' },
    { key: 'last',   label: '지난달' },
    { key: 'three',  label: '최근 3개월' },
    { key: 'year',   label: '올해' },
    { key: 'lastyr', label: '지난해' },
];
function presetRange(key) {
    const t = new Date(), y = t.getFullYear(), m = t.getMonth();
    if (key === 'month')  return [new Date(y, m, 1), new Date(y, m + 1, 0), 'DAY'];
    if (key === 'last')   return [new Date(y, m - 1, 1), new Date(y, m, 0), 'DAY'];
    if (key === 'three')  return [new Date(y, m - 2, 1), new Date(y, m + 1, 0), 'MONTH'];
    if (key === 'year')   return [new Date(y, 0, 1), new Date(y, 11, 31), 'MONTH'];
    return [new Date(y - 1, 0, 1), new Date(y - 1, 11, 31), 'MONTH'];
}
const UNITS  = [{ value: 'DAY', label: '일별' }, { value: 'MONTH', label: '월별' }];
const search = reactive({ from: '', to: '', unit: 'DAY', partner_idx: '', keyword: '', spec: '', material: '' });
const kw = reactive({ keyword: '', spec: '', material: '' });   // 치는 중 — Enter 로 조건에 넣는다
const applyKw = () => { for (const k of ['keyword', 'spec', 'material']) search[k] = (kw[k] ?? '').trim(); };
const preset  = ref('month');
function applyPreset(key) {
    const [f, t, u] = presetRange(key);
    Object.assign(search, { from: ymd(f), to: ymd(t), unit: u });
    preset.value = key;
}
const days  = computed(() => search.from && search.to ? Math.round((new Date(search.to) - new Date(search.from)) / 86400000) : 0);
const dayOk = computed(() => days.value < DAY_LIMIT);

const partners = ref([]);
const partnerOptions = computed(() => [{ value: '', label: `${conf.value.partnerWord} 전체` }, ...partners.value.map(p => ({ value: p.partner_idx, label: p.partner_name }))]);

// ---- 데이터 ----
const EMPTY = { amount: 0, docs: 0, partners: 0, items: 0 };
const data = reactive({ unit: 'DAY', range: null, prev: null, summary: { ...EMPTY }, prevSummary: { ...EMPTY }, trend: [], partners: [], items: [] });
const loading = ref(false);
let seq = 0;
async function load() {
    if (!search.from || !search.to) return;
    if (search.from > search.to) { showFlash('시작일이 종료일보다 늦습니다.', true); return; }
    const my = ++seq;
    loading.value = true;
    try {
        const params = Object.fromEntries(Object.entries(search).filter(([, v]) => v !== '' && v !== null));
        const { data: d } = await window.axios.get(route(`${conf.value.route}.data`), { params });
        if (my !== seq) return;
        Object.assign(data, d);
    } catch (e) {
        if (my !== seq) return;
        const msg = e.response?.status === 422 ? Object.values(e.response.data.errors ?? {}).flat()[0] : null;
        showFlash(msg || `${conf.value.title}을 불러오지 못했습니다.`, true);
    } finally {
        if (my === seq) loading.value = false;
    }
}
watch(() => [search.from, search.to, search.unit, search.partner_idx, search.keyword, search.spec, search.material], load);
watch(() => search.keyword, (v) => { if (v !== kw.keyword) kw.keyword = v; });

const unitShown = computed(() => data.unit);
const short     = (s) => s ? s.replaceAll('-', '.') : '';
const rangeText = computed(() => data.range ? `${short(data.range.from)} ~ ${short(data.range.to)}` : '');
const prevRangeText = computed(() => data.prev ? `${short(data.prev.from)} ~ ${short(data.prev.to)}` : '');

// ---- 숫자 ----
const fmt  = (v) => fmtNum(Math.round(Number(v) || 0));
const diff = (a, b) => b ? Math.round((a - b) / b * 1000) / 10 : null;
const cards = computed(() => {
    const s = data.summary, p = data.prevSummary, cf = conf.value;
    return [
        { key: 'amount',   label: cf.amountLabel,              value: s.amount,   prev: p.amount,   unit: '원', accent: true },
        { key: 'docs',     label: cf.docLabel,                 value: s.docs,     prev: p.docs,     unit: '건' },
        { key: 'partners', label: `${cf.partnerWord} 수`,      value: s.partners, prev: p.partners, unit: '곳' },
        { key: 'items',    label: '품목 수',                   value: s.items,    prev: p.items,    unit: '개' },
    ].map(c => ({ ...c, diff: diff(c.value, c.prev) }));
});
// 네 카드 모두 같은 기준 ( 12-23 ) — 판매 = 늘면 초록 · 줄면 빨강 / 구매 = 비용이라 반대 ( 줄면 초록 · 늘면 빨강 ) · 0% 회색
const diffClass = (c) => conf.value.upGood === null || c.diff === 0 ? 'bg-gray-100 text-gray-700' : (c.diff > 0) === conf.value.upGood ? 'bg-green-50 text-green-700' : 'bg-red-50 text-red-600';

// ---- 추이 ----
const trendLabel = (k) => {
    if (data.unit === 'DAY') { const [, m, d] = k.split('-'); return `${+m}/${+d}`; }
    const [y, m] = k.split('-');
    const oneYear = data.trend.length && data.trend[0].key.slice(0, 4) === data.trend[data.trend.length - 1].key.slice(0, 4);
    return oneYear ? `${+m}월` : `${y.slice(2)}.${m}`;
};
const trendData = computed(() => ({
    labels: data.trend.map(t => trendLabel(t.key)),
    datasets: [{ label: conf.value.amountLabel, data: data.trend.map(t => t.amount), backgroundColor: C.blue, hoverBackgroundColor: '#1f5fae',
        borderRadius: { topLeft: 4, topRight: 4 }, borderSkipped: 'start', maxBarThickness: 34 }],
}));
const axis = { grid: { color: '#eef2f7' }, border: { display: false }, ticks: { color: COLORS.gray400, font: { size: 11 } } };
const manwon = (v) => Math.abs(v) >= 100000000 ? `${fmtNum(Math.round(v / 10000000) / 10)}억` : Math.abs(v) >= 10000 ? `${fmtNum(Math.round(v / 10000))}만` : fmtNum(v);
const trendOptions = computed(() => ({
    responsive: true, maintainAspectRatio: false, animation: false,
    interaction: { mode: 'index', intersect: false },
    plugins: {
        legend: { display: false },
        tooltip: {
            backgroundColor: '#fff', titleColor: COLORS.gray500, bodyColor: '#1f2937', borderColor: '#e2e8f0', borderWidth: 1, padding: 10, displayColors: false,
            callbacks: {
                title: (items) => short(data.trend[items[0].dataIndex]?.key),
                label: (c) => [`${conf.value.amountLabel} ${fmt(c.raw)}원`, `${conf.value.docLabel} ${fmt(data.trend[c.dataIndex]?.docs)}건`],
            },
        },
    },
    scales: {
        x: { ...axis, grid: { display: false }, ticks: { ...axis.ticks, maxRotation: 0, autoSkipPadding: 8 } },
        y: { ...axis, beginAtZero: true, ticks: { ...axis.ticks, callback: manwon } },
    },
}));

// ---- TOP 10 ----
function topRows(list, labelOf, keyOf, isPicked) {
    const sum = list.reduce((s, r) => s + r.amount, 0);
    const pct = (a) => sum ? (a / sum * 100).toFixed(1) : '0.0';
    const top = list.slice(0, TOP_N).map(r => ({ key: keyOf(r), label: labelOf(r), amount: r.amount, pct: pct(r.amount), src: r, picked: isPicked(r) }));
    const rest = list.slice(TOP_N);
    if (rest.length) {
        const a = rest.reduce((s, r) => s + r.amount, 0);
        top.push({ key: '_other', label: `기타 ${rest.length}개`, amount: a, pct: pct(a), other: true });
    }
    const max = Math.max(1, ...top.map(r => r.amount));
    return top.map(r => ({ ...r, width: Math.max(0, r.amount / max * 100) }));
}
const rankCards = computed(() => [
    {
        key: 'partner', title: conf.value.partnerWord, hint: '누르면 그곳만', total: data.partners.length, countUnit: '곳',
        rows: topRows(data.partners, r => r.name, r => `p${r.partner_idx}`, r => String(r.partner_idx) === String(search.partner_idx)),
        pick: (x) => { search.partner_idx = String(x.src.partner_idx) === String(search.partner_idx) ? '' : x.src.partner_idx; },
    },
    {
        key: 'item', title: '품목', hint: '누르면 그 품목만', total: data.items.length, countUnit: '개',
        rows: topRows(data.items, r => itemLabel(r), r => `i${r.item_idx}`, r => !!search.keyword && search.keyword === r.item_code),
        pick: (x) => { search.keyword = search.keyword === x.src.item_code ? '' : (x.src.item_code ?? ''); },
    },
]);

// ---- 상세 표 ----
const TABS = [{ key: 'partner', label: '거래처별' }, { key: 'item', label: '품목별' }];
const tab  = ref('partner');
const share = (list) => { const sum = list.reduce((s, r) => s + r.amount, 0); return (a) => sum ? Math.round(a / sum * 1000) / 10 : 0; };
const tableRows = computed(() => {
    const list = tab.value === 'partner' ? data.partners : data.items;
    const p = share(list);
    return list.map((r, i) => ({ ...r, key: tab.value === 'partner' ? `p${r.partner_idx}` : `i${r.item_idx}`, rank: i + 1, pct: p(r.amount) }));
});
const tableCols = computed(() => {
    const cf = conf.value;
    const tail = [
        { header: '금액 ( 원 )', name: 'amount', right: true, bold: true, show: r => fmt(r.amount) },
        { header: '비율 ( % )', name: 'pct', right: true, muted: true, show: r => r.pct.toFixed(1) },
    ];
    if (tab.value === 'partner') return [
        { header: '순위', name: 'rank', muted: true },
        { header: cf.partnerWord, name: 'name' },
        { header: cf.docLabel, name: 'docs', right: true, show: r => fmt(r.docs) },
        { header: '품목 수', name: 'items', right: true, show: r => fmt(r.items) },
        ...tail,
    ];
    return [
        { header: '순위', name: 'rank', muted: true },
        { header: '품번', name: 'item_code' },
        { header: '품명', name: 'item_name' },
        { header: '규격', name: 'spec', muted: true },
        ...(cf.itemDetail ? [{ header: '재질', name: 'material', muted: true }] : []),
        { header: '수량', name: 'qty', right: true, show: r => `${fmtNum(r.qty)} ${r.spec_unit ?? ''}` },
        { header: cf.docLabel, name: 'docs', right: true, show: r => fmt(r.docs) },
        { header: `${cf.partnerWord} 수`, name: 'partners', right: true, show: r => fmt(r.partners) },
        ...tail,
    ];
});
const exportColumns = computed(() => {
    const cols = tableCols.value.map(c => ({ header: c.header, name: c.name }));
    if (tab.value === 'item') cols.splice(cols.findIndex(c => c.name === 'qty') + 1, 0, { header: '단위', name: 'spec_unit' });
    return cols;
});

onMounted(async () => {
    applyPreset('month');
    try { const { data: d } = await window.axios.get(route(`${conf.value.route}.formData`)); partners.value = d.partners ?? []; }
    catch (e) { partners.value = []; }
});
</script>

<style scoped>
.bi { background: #f2f5fa; }
.bi-filter { background: rgba(242, 245, 250, 0.96); backdrop-filter: blur(4px); }
.bi-card { background: #fff; border-radius: 18px; padding: 18px 20px; box-shadow: 0 6px 24px rgba(30, 64, 120, 0.06); min-width: 0; }
.bi-title { font-size: 13px; font-weight: 600; color: #475569; }
</style>
