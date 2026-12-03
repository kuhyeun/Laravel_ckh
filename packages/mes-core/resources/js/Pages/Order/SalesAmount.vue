<!-- 수주금액관리 ( 2004 · 11-30 ) / 수주관리 > 수주 금액관리 — 조회 전용
     - 검색 : 수주관리와 같다 ( 기간 수주일 / 납품일 · 검색어 · 고객사 · 상태 ) + [차이 있는 것만] ( 수주 금액 ≠ 출하 금액 )
     - 위 : 합계 카드 ( 검색 조건 전체 ) — 수주 · 출하 · 거래명세서 · 미출하 · 단가 차이
     - 목록 : 수주관리와 같은 트리 ( 수주 → 품목 줄 · 줄 하나면 한 행 ) · 서버 페이징 · 정렬
         수주 금액 · 출하 수량 · 출하 금액 · 명세서 금액 · 미출하 금액 · 단가 차이 · 차이( 수주 − 출하 )
         색 : 0 = 회색 · 미출하 남음 = 주황 · 단가 차이 · 넘게 출하 = 빨강 · 명세서가 출하와 다르면 빨강
     - 계산 = 서버 SalesAmountController ( 출하 = 출하 완료만 · 명세서 = 유효한 것의 공급가액 ) · 엑셀 = 줄 단위 -->
<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">
        <!-- 검색바 -->
        <SearchBar :model-value="search" :date-bases="DATE_BASES" :fields="SEARCH_FIELDS" :loading="loading" :blank="blankFilters" @search="loadFirstPage">
            <BaseSelect v-model="search.partner_idx" :options="partnerFilterOptions" class="w-44" />
            <BaseSelect v-model="search.status" :options="STATUS_FILTER_OPTIONS" class="w-32" />
            <label class="inline-flex items-center gap-1.5 text-sm text-gray-600 cursor-pointer select-none whitespace-nowrap">
                <input type="checkbox" class="accent-blue-600" v-model="search.diff_only" true-value="1" false-value="" /> 차이 있는 것만
            </label>
        </SearchBar>

        <!-- 합계 -->
        <div class="grid grid-cols-5 gap-2 mb-3 shrink-0">
            <div v-for="c in cards" :key="c.key" class="px-4 py-2.5 rounded border-2 bg-white" :class="c.border">
                <p class="text-xs text-gray-500">{{ c.label }}</p>
                <p class="text-xl font-bold tabular-nums" :class="c.text">{{ won(summary[c.key]) }}</p>
                <p class="text-[11px] text-gray-400">{{ c.hint }}</p>
            </div>
        </div>

        <!-- 목록 -->
        <div class="flex-1 min-w-0 flex flex-col border border-gray-200 overflow-hidden">
            <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                <span class="text-sm font-semibold text-gray-600">수주 금액 · <span class="text-xs text-gray-400">{{ paging.total.toLocaleString() }} 건</span></span>
                <div class="flex items-center gap-1.5">
                    <GridSettingButton :grid="mainGrid" />
                    <ExcelExportButton :rows="exportRows" :columns="exportColumns" filename="수주금액" />
                </div>
            </div>
            <div class="flex-1 min-h-0 flex flex-col">
                <DataGrid ref="mainGrid" :loading="loading" setting-key="main" class="flex-1" :data="rows" :columns="columns" :options="gridOptions"
                    :pagination="paging" empty-text="조건에 맞는 수주가 없습니다." @page="onPage" @sort="onSort" />
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import AppLayout from '@core/Layouts/AppLayout.vue';
import DataGrid from '@core/Components/Common/DataGrid.vue';
import GridSettingButton from '@core/Components/Common/GridSettingButton.vue';
import ExcelExportButton from '@core/Components/Common/ExcelExportButton.vue';
import SearchBar from '@core/Components/Common/SearchBar.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import { itemLabel, fmtNum } from '@core/Utils/format';
import { ditto, escapeHtml, pick, mergeSingleLine } from '@core/Utils/gridTree';
import { STATUS_FILTER_OPTIONS, orderStatusLabel, orderStatusColor, lineStatusLabel } from '@core/Components/Order/orderCodes';
import { COLORS } from '@core/Utils/colors';
import { useToast } from '@core/Composables/useToast';

defineOptions({ layout: AppLayout });
const mainGrid = ref(null);
const { showFlash } = useToast();

// ---- 검색 ( 수주관리와 같다 ) ----
const DATE_BASES = [{ value: 'order_date', label: '수주일' }, { value: 'due_date', label: '납품일' }];
const SEARCH_FIELDS = [
    { value: 'order_no', label: '수주번호' }, { value: 'order_name', label: '프로젝트명' }, { value: 'customer_po_no', label: '고객 발주번호' },
    { value: 'item_code', label: '품번' }, { value: 'item_name', label: '품명' },
];
const blankFilters = () => ({ partner_idx: '', status: '', diff_only: '' });
const search = reactive({ date_basis: 'order_date', from: '', to: '', keyword: '', ...blankFilters() });
const partners = ref([]);
const partnerFilterOptions = computed(() => [{ value: '', label: '고객사 전체' }, ...partners.value.map(p => ({ value: p.partner_idx, label: p.partner_name }))]);

// ---- 합계 ----
const summary = reactive({ order: 0, ship: 0, invoice: 0, unship: 0, price_diff: 0 });
const won = (v) => `${fmtNum(Math.round(Number(v) || 0))}`;
const cards = computed(() => [
    { key: 'order',      label: '수주 금액',      hint: '수량 × 수주 단가',              border: 'border-gray-300',  text: 'text-gray-900' },
    { key: 'ship',       label: '출하 금액',      hint: '출하 완료만',                    border: 'border-blue-300',  text: 'text-blue-700' },
    { key: 'invoice',    label: '거래명세서 금액', hint: '유효한 명세서 공급가액',          border: 'border-indigo-300', text: Math.round(summary.invoice) !== Math.round(summary.ship) ? 'text-red-600' : 'text-indigo-700' },
    { key: 'unship',     label: '미출하 금액',    hint: '( 수주 − 출하 수량 ) × 수주 단가', border: 'border-amber-300', text: summary.unship < 0 ? 'text-red-600' : summary.unship > 0 ? 'text-amber-700' : 'text-gray-400' },
    { key: 'price_diff', label: '단가 차이',      hint: '출하 단가를 바꾼 만큼',           border: 'border-red-300',   text: Math.round(summary.price_diff) !== 0 ? 'text-red-600' : 'text-gray-400' },
]);

// ---- 그리드 ----
const gridOptions = { treeColumnOptions: { name: 'order_no', useIcon: false, useCascadingCheckbox: false } };
const num = (v) => (v === null || v === undefined || v === '') ? '' : fmtNum(v);
const money = (v, tone = '') => {
    const n = Math.round(Number(v) || 0);
    const color = n === 0 ? COLORS.gray400 : tone === 'red' ? COLORS.red600 : tone === 'amber' ? '#b45309' : tone === 'blue' ? '#1d4ed8' : '';
    return color ? `<span style="color:${color}">${fmtNum(n)}</span>` : fmtNum(n);
};
const val = (r, k) => r[k];   // 머리 = 합계 · 줄 = 그 줄 ( 서버가 같은 키로 )
const columns = [
    // 품목 줄 : 줄 번호 대신 품번 ( 11-30 )
    { header: '수주번호', name: 'order_no', className: 'cursor-pointer', width: 170, sortable: true, formatter: ({ row }) => row.is_line ? `<span style="color:${COLORS.gray500}">${escapeHtml(row.item_code ?? '')}</span>` : row.order_no },
    { header: '수주일', name: 'order_date', width: 95, align: 'center', sortable: true, formatter: ditto(r => r.order_date ?? '') },
    { header: '고객사', name: 'partner_name', width: 130, sortable: true, formatter: ditto(r => escapeHtml(r.partner_name)) },
    { header: '품목', name: 'item_summary', minWidth: 200, sortable: true, escapeHTML: true, formatter: pick(r => r.item_summary, r => itemLabel(r)) },
    { header: '수량', name: 'qty', width: 90, align: 'right', formatter: pick(() => '', r => `${num(r.qty)} ${r.spec_unit ?? ''}`) },
    { header: '수주 단가', name: 'unit_price', width: 100, align: 'right', formatter: pick(() => '', r => num(r.unit_price)) },
    { header: '수주 금액', name: 'total_amount', width: 120, align: 'right', sortable: true, formatter: ({ row }) => money(val(row, 'amount')) },
    { header: '출하 수량', name: 'ship_qty', width: 90, align: 'right', formatter: pick(() => '', r => num(r.ship_qty)) },
    { header: '출하 금액', name: 'ship_amount', width: 120, align: 'right', formatter: ({ row }) => money(row.ship_amount, 'blue') },
    { header: '명세서 금액', name: 'invoice_amount', width: 120, align: 'right',
      formatter: ({ row }) => money(row.invoice_amount, Math.round(row.invoice_amount) !== Math.round(row.ship_amount) ? 'red' : '') },
    { header: '미출하 금액', name: 'unship_amount', width: 120, align: 'right', formatter: ({ row }) => money(row.unship_amount, row.unship_amount < 0 ? 'red' : 'amber') },
    { header: '단가 차이', name: 'price_diff', width: 100, align: 'right', formatter: ({ row }) => money(row.price_diff, 'red') },
    { header: '차이 ( 수주 − 출하 )', name: 'diff', width: 140, align: 'right',
      formatter: ({ row }) => { const n = Math.round(row.diff); return n === 0 ? money(0) : `<b>${money(n, n < 0 ? 'red' : 'amber')}</b>`; } },
    { header: '상태', name: 'status', width: 75, align: 'center',
      formatter: ({ row }) => row.is_line ? `<span style="color:${COLORS.gray500}">${lineStatusLabel(row.line_status)}</span>`
          : `<span style="color:${orderStatusColor(row.status)};font-weight:600">${orderStatusLabel(row.status)}</span>` },
];

const rows    = ref([]);
const loading = ref(false);
const paging  = reactive({ page: 1, perPage: 50, total: 0 });
const sort    = reactive({ key: '', dir: '' });

function params(extra = {}) {
    const p = { ...search, ...extra };
    if (sort.key) Object.assign(p, { sort: sort.key, dir: sort.dir });
    return Object.fromEntries(Object.entries(p).filter(([, v]) => v !== '' && v !== null && v !== undefined));
}
async function load() {
    loading.value = true;
    try {
        const { data } = await window.axios.get(route('order.amount.list'), { params: params({ page: paging.page, perPage: paging.perPage }) });
        rows.value     = mergeSingleLine(data.rows ?? [], { prefer: 'head', lockChildren: true });
        paging.total   = data.total ?? 0;
        paging.page    = data.page ?? 1;
        paging.perPage = data.perPage ?? paging.perPage;
        Object.assign(summary, data.summary ?? {});
    } catch (e) {
        const msg = e.response?.status === 422 ? Object.values(e.response.data.errors ?? {}).flat()[0] : null;
        showFlash(msg || '수주 금액을 불러오지 못했습니다.', true);
    } finally {
        loading.value = false;
    }
}
function loadFirstPage() { paging.page = 1; load(); }
function onPage({ page: p, perPage }) { paging.page = p; paging.perPage = perPage; load(); }
function onSort({ key, dir }) { sort.key = key; sort.dir = dir; loadFirstPage(); }

// ---- 엑셀 : 줄 단위 ----
const exportColumns = [
    { header: '수주번호', name: 'order_no' }, { header: '수주일', name: 'order_date' }, { header: '고객사', name: 'partner_name' },
    { header: '품번', name: 'item_code' }, { header: '품명', name: 'item_name' }, { header: '규격', name: 'item_spec' },
    { header: '수량', name: 'qty' }, { header: '단위', name: 'spec_unit' }, { header: '수주 단가', name: 'unit_price' }, { header: '수주 금액', name: 'amount' },
    { header: '출하 수량', name: 'ship_qty' }, { header: '출하 금액', name: 'ship_amount' }, { header: '명세서 금액', name: 'invoice_amount' },
    { header: '미출하 금액', name: 'unship_amount' }, { header: '단가 차이', name: 'price_diff' }, { header: '차이 ( 수주 − 출하 )', name: 'diff' },
    { header: '상태', name: 'status_label' },
];
async function exportRows() {
    const { data } = await window.axios.get(route('order.amount.list'), { params: params({ export: 1 }) });
    return (data.rows ?? []).flatMap(o => (o._children ?? []).map(l => ({ ...l, status_label: orderStatusLabel(o.status) })));
}

onMounted(async () => {
    try { const { data } = await window.axios.get(route('order.amount.formData')); partners.value = data.partners ?? []; }
    catch (e) { partners.value = []; }
});
</script>
