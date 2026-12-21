<!-- 수주이력관리 ( 2003 · 11-30 ) / 수주관리 > 수주이력관리 — 조회 전용 · 「이 수주에 언제 · 누가 · 무엇을 했나」
     - 검색 : 수주관리와 같다 + [변경 있는 것만]
     - 왼쪽 : 수주 목록 ( 수주번호 · 수주일 · 고객사 · 품목 · 금액 · 상태 · 변경 횟수 · 마지막 변경 ) — 줄을 누르면 오른쪽
     - 오른쪽 : [변경 이력] 저장할 때마다 바뀐 칸만 ( 머리 · 품목 추가 / 삭제 / 바뀜 · 합계 금액 — 줄 번호 대신 품목 ) — 이 기능을 만든 뒤( 11-30 )부터
               [흐름] 등록 · 변경 · 작업지시 · 생산 시작 · 제품 입고 · 출하 등록 / 완료 / 취소 · 거래명세서 ( 이미 있는 데이터 — 지난 수주도 )
     - 서버 SalesHistoryController · 기록 SalesOrderHistory -->
<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">
        <SearchBar :model-value="search" :date-bases="DATE_BASES" :fields="SEARCH_FIELDS" :loading="loading" :blank="blankFilters" @search="loadFirstPage">
            <BaseSelect v-model="search.partner_idx" :options="partnerFilterOptions" class="w-44" />
            <BaseSelect v-model="search.status" :options="STATUS_FILTER_OPTIONS" class="w-32" />
            <label class="inline-flex items-center gap-1.5 text-sm text-gray-600 cursor-pointer select-none whitespace-nowrap">
                <input type="checkbox" class="accent-blue-600" v-model="search.changed_only" true-value="1" false-value="" /> 변경 있는 것만
            </label>
        </SearchBar>

        <div class="flex-1 min-h-0 flex gap-3">
            <!-- 왼쪽 : 수주 목록 -->
            <div class="flex-1 min-w-0 flex flex-col border border-gray-200 overflow-hidden">
                <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                    <span class="text-sm font-semibold text-gray-600">수주 · <span class="text-xs text-gray-400">{{ paging.total.toLocaleString() }} 건</span></span>
                    <GridSettingButton :grid="mainGrid" />
                </div>
                <div class="flex-1 min-h-0 flex flex-col">
                    <DataGrid ref="mainGrid" :loading="loading" setting-key="main" class="flex-1" :data="rows" :columns="columns" :options="{}"
                        :pagination="paging" empty-text="조건에 맞는 수주가 없습니다." active-field="sales_order_idx" :active-key="pickedIdx" @row-click="pick" @page="onPage" @sort="onSort" />
                </div>
            </div>

            <!-- 오른쪽 : 상세 -->
            <div class="w-[38%] shrink-0 min-h-0 flex flex-col border border-gray-200 overflow-hidden">
                <div v-if="!detail" class="flex-1 flex items-center justify-center text-sm text-gray-400">{{ detailLoading ? '불러오는 중…' : '왼쪽에서 수주를 고르세요.' }}</div>
                <template v-else>
                    <div class="shrink-0 px-3 py-2 bg-gray-50/70 border-b flex items-center gap-3">
                        <span class="font-semibold">{{ detail.order.order_no }}</span>
                        <span class="text-sm text-gray-500">{{ detail.order.partner_name }}</span>
                        <span class="text-sm font-semibold" :style="{ color: orderStatusColor(detail.order.status) }">{{ orderStatusLabel(detail.order.status) }}</span>
                        <span class="ml-auto text-sm text-gray-600 tabular-nums">{{ won(detail.order.total_amount) }}원</span>
                    </div>
                    <div class="shrink-0 px-3 pt-2 flex gap-1 border-b">
                        <button v-for="t in TABS" :key="t.key" type="button" class="px-3 py-1.5 text-sm border-b-2 -mb-px"
                            :class="tab === t.key ? 'border-blue-600 text-blue-700 font-semibold' : 'border-transparent text-gray-500 hover:text-gray-700'" @click="tab = t.key">
                            {{ t.label }} <span class="text-xs text-gray-400">{{ t.key === 'changes' ? detail.changes.length : detail.timeline.length }}</span>
                        </button>
                        <!-- 흐름 정렬 ( 12-02 · LOT 입출고이력과 같은 단추 ) — 기본 오래된순 -->
                        <button v-if="tab === 'timeline' && detail.timeline.length > 1" type="button"
                            class="ml-auto self-center mb-1 shrink-0 inline-flex items-center gap-1 h-[26px] px-2 rounded border border-gray-300 bg-white text-xs text-gray-600 hover:border-blue-400 hover:text-blue-700"
                            :title="flowDir === 'desc' ? '누르면 오래된 것부터' : '누르면 최신 것부터'" @click="flowDir = flowDir === 'desc' ? 'asc' : 'desc'">
                            발생 시각 <b class="text-gray-800">{{ flowDir === 'desc' ? '최신순 ↓' : '오래된순 ↑' }}</b>
                        </button>
                    </div>

                    <!-- 변경 이력 -->
                    <div v-if="tab === 'changes'" class="flex-1 min-h-0 overflow-y-auto p-3 space-y-3">
                        <p v-if="!detail.changes.length" class="py-8 text-center text-sm text-gray-400">변경 이력이 없습니다.</p>
                        <div v-for="c in detail.changes" :key="c.log_idx" class="rounded border" :class="ACTION_BORDER[c.action] ?? 'border-gray-200'">
                            <div class="px-3 py-1.5 flex items-center gap-2 border-b bg-gray-50/60 text-sm">
                                <span class="px-1.5 rounded text-xs font-semibold" :class="ACTION_BADGE[c.action] ?? 'bg-gray-100 text-gray-600'">{{ c.action_label }}</span>
                                <span class="tabular-nums text-gray-600">{{ c.at }}</span>
                                <span class="text-gray-500">{{ c.by || '' }}</span>
                                <span v-if="c.total_before !== null && c.total_after !== null && Math.round(c.total_before) !== Math.round(c.total_after)" class="ml-auto text-xs tabular-nums">
                                    합계 <span class="text-gray-400 line-through">{{ won(c.total_before) }}</span> → <b :class="c.total_after > c.total_before ? 'text-blue-700' : 'text-red-600'">{{ won(c.total_after) }}</b>
                                </span>
                                <span v-else-if="c.action === 'CREATE' && c.total_after !== null" class="ml-auto text-xs tabular-nums text-gray-600">합계 {{ won(c.total_after) }}</span>
                            </div>
                            <ul class="px-3 py-2 space-y-1 text-sm">
                                <li v-for="(x, i) in c.changes" :key="i" class="leading-5">
                                    <template v-if="x.scope === 'head'">
                                        <span class="text-gray-500">{{ x.field }}</span> <span class="text-gray-400 line-through">{{ x.before || '( 없음 )' }}</span> → <b>{{ x.after || '( 없음 )' }}</b>
                                    </template>
                                    <template v-else>
                                        <span class="font-medium">{{ x.item }}</span>   <!-- 줄 번호 대신 품목 ( 11-30 ) -->
                                        <!-- 추가 · 삭제 표시는 줄 맨 끝 ( 12-17 ) -->
                                        <template v-if="x.kind === 'add'"> <span class="text-gray-500">( {{ qty(x.qty, x.unit) }}<template v-if="x.unit_price"> · 단가 {{ won(x.unit_price) }}</template><template v-if="x.due_date"> · 납품 {{ x.due_date }}</template> )</span><span class="ml-2 text-blue-700">추가됨</span></template>
                                        <template v-else-if="x.kind === 'remove'"> <span class="text-gray-500">( {{ qty(x.qty, x.unit) }} )</span><span class="ml-2 text-red-600">삭제</span></template>
                                        <template v-else>
                                            <span v-for="(f, j) in x.fields" :key="j" class="ml-1"><span class="text-gray-500">{{ f.field }}</span> <span class="text-gray-400 line-through">{{ fieldText(f.field, f.before, x.unit) }}</span> → <b>{{ fieldText(f.field, f.after, x.unit) }}</b><template v-if="j < x.fields.length - 1"> ·</template></span>
                                        </template>
                                    </template>
                                </li>
                                <li v-if="!c.changes.length" class="text-gray-400">{{ c.action === 'DELETE' ? '수주를 지웠습니다.' : '바뀐 칸 없음' }}</li>
                            </ul>
                        </div>
                    </div>

                    <!-- 흐름 -->
                    <div v-else class="flex-1 min-h-0 overflow-y-auto p-3">
                        <ol class="relative ml-2 border-l-2 border-gray-200">
                            <li v-for="(e, i) in flowRows" :key="i" class="relative pl-5 pb-4 last:pb-0">
                                <span class="absolute -left-[7px] top-1.5 w-3 h-3 rounded-full ring-2 ring-white" :style="{ background: KIND_COLOR[e.kind] ?? '#9ca3af' }"></span>
                                <div class="flex items-baseline gap-2">
                                    <span class="text-xs tabular-nums text-gray-400 w-28 shrink-0">{{ e.at }}</span>
                                    <span class="text-sm font-semibold" :style="{ color: e.kind === 'cancel' ? '#dc2626' : '' }">{{ e.title }}</span>
                                </div>
                                <p v-if="e.detail" class="pl-[7.5rem] text-xs text-gray-500">{{ e.detail }}</p>
                            </li>
                        </ol>
                    </div>
                </template>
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
import SearchBar from '@core/Components/Common/SearchBar.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import { fmtNum } from '@core/Utils/format';
import { escapeHtml } from '@core/Utils/gridTree';
import { STATUS_FILTER_OPTIONS, orderStatusLabel, orderStatusColor } from '@core/Components/Order/orderCodes';
import { COLORS } from '@core/Utils/colors';
import { useToast } from '@core/Composables/useToast';

defineOptions({ layout: AppLayout });
const mainGrid = ref(null);
const { showFlash } = useToast();

const DATE_BASES = [{ value: 'order_date', label: '수주일' }, { value: 'due_date', label: '납품일' }];
const SEARCH_FIELDS = [
    { value: 'order_no', label: '수주번호' }, { value: 'order_name', label: '프로젝트명' }, { value: 'customer_po_no', label: '고객 발주번호' },
    { value: 'item_code', label: '품번' }, { value: 'item_name', label: '품명' },
];
const blankFilters = () => ({ partner_idx: '', status: '', changed_only: '' });
const search = reactive({ date_basis: 'order_date', from: '', to: '', keyword: '', ...blankFilters() });
const partners = ref([]);
const partnerFilterOptions = computed(() => [{ value: '', label: '고객사 전체' }, ...partners.value.map(p => ({ value: p.partner_idx, label: p.partner_name }))]);

const won = (v) => fmtNum(Math.round(Number(v) || 0));
const qty = (v, unit) => `${fmtNum(v)}${unit ? ' ' + unit : ''}`;
const fieldText = (field, v, unit) => v === null || v === undefined || v === '' ? '( 없음 )'
    : field === '수량' ? qty(v, unit) : ['단가', '금액'].includes(field) ? won(v) : v;

const columns = [
    { header: '수주번호', name: 'order_no', width: 140, sortable: true, className: 'cursor-pointer' },
    { header: '수주일', name: 'order_date', width: 95, align: 'center', sortable: true, className: 'cursor-pointer' },
    { header: '고객사', name: 'partner_name', width: 130, sortable: true, className: 'cursor-pointer', escapeHTML: true },
    { header: '품목', name: 'item_summary', minWidth: 160, sortable: true, className: 'cursor-pointer', escapeHTML: true },
    { header: '금액', name: 'total_amount', width: 110, align: 'right', sortable: true, className: 'cursor-pointer', formatter: ({ value }) => won(value) },
    { header: '상태', name: 'status', width: 65, align: 'center', className: 'cursor-pointer',
      formatter: ({ value }) => `<span style="color:${orderStatusColor(value)};font-weight:600">${orderStatusLabel(value)}</span>` },
    { header: '변경', name: 'change_count', width: 60, align: 'center', sortable: true, className: 'cursor-pointer',
      formatter: ({ value }) => value > 0 ? `<b style="color:${COLORS.blue700 ?? '#1d4ed8'}">${value}</b>` : `<span style="color:${COLORS.gray400}">0</span>` },
    { header: '마지막 변경', name: 'last_change_at', width: 170, sortable: true, className: 'cursor-pointer',
      formatter: ({ row }) => row.last_change_at ? `${row.last_change_at.slice(5)}${row.last_change_by ? ` · ${escapeHtml(row.last_change_by)}` : ''}` : '' },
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
        const { data } = await window.axios.get(route('order.history.list'), { params: params({ page: paging.page, perPage: paging.perPage }) });
        rows.value = data.rows ?? [];
        paging.total = data.total ?? 0; paging.page = data.page ?? 1; paging.perPage = data.perPage ?? paging.perPage;
    } catch (e) {
        const msg = e.response?.status === 422 ? Object.values(e.response.data.errors ?? {}).flat()[0] : null;
        showFlash(msg || '수주 이력을 불러오지 못했습니다.', true);
    } finally {
        loading.value = false;
    }
}
function loadFirstPage() { paging.page = 1; load(); }
function onPage({ page: p, perPage }) { paging.page = p; paging.perPage = perPage; load(); }
function onSort({ key, dir }) { sort.key = key; sort.dir = dir; loadFirstPage(); }

// ---- 상세 ----
const TABS = [{ key: 'changes', label: '변경 이력' }, { key: 'timeline', label: '흐름' }];
// 흐름 정렬 ( 12-02 ) — 서버는 오래된 것부터 · desc 면 뒤집어 보인다 ( 다른 수주를 골라도 고른 순서 그대로 )
const flowDir  = ref('asc');
const flowRows = computed(() => {
    const list = detail.value?.timeline ?? [];
    return flowDir.value === 'desc' ? [...list].reverse() : list;
});
const tab = ref('changes');
const detail = ref(null);
const detailLoading = ref(false);
const pickedIdx = ref(null);   // 목록에서 고른 수주 ( 오른쪽 상세와 같은 줄 색칠 · 12-21 )
const ACTION_BADGE  = { CREATE: 'bg-blue-50 text-blue-700', UPDATE: 'bg-amber-50 text-amber-800', DATES: 'bg-amber-50 text-amber-800', STATUS: 'bg-violet-50 text-violet-700', CANCEL: 'bg-red-50 text-red-600', DELETE: 'bg-red-50 text-red-600' };
const ACTION_BORDER = { CANCEL: 'border-red-200', DELETE: 'border-red-200' };
const KIND_COLOR    = { order: '#2563eb', change: '#d97706', wo: '#7c3aed', run: '#0891b2', stock: '#059669', ship: '#64748b', shipped: '#16a34a', invoice: '#4f46e5', cancel: '#dc2626' };
async function pick(row) {
    if (!row?.sales_order_idx) return;
    pickedIdx.value = row.sales_order_idx;
    detailLoading.value = true;
    try {
        const { data } = await window.axios.get(route('order.history.detail', row.sales_order_idx));
        detail.value = data;
    } catch (e) {
        showFlash('수주 이력을 불러오지 못했습니다.', true);
    } finally {
        detailLoading.value = false;
    }
}

onMounted(async () => {
    try { const { data } = await window.axios.get(route('order.history.formData')); partners.value = data.partners ?? []; }
    catch (e) { partners.value = []; }
});
</script>
