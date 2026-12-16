<!-- [수주 목록] 탭 본문 ( 12-16 · 생산계획관리 · 작업지시관리 공용 ) — 입고관리 [입고 대기]와 같은 모양
     - 수주 품목 줄 하나 = 한 행 · 납품일 순( 지난 납품일 빨강 ) · 서버 페이징 · 처음 거르기 = 미계획 / 미작업지시 ( 일부만 된 줄 포함 )
     - 행 누르기 · 체크 → 버튼 = pick( 줄 목록 ) — 등록 창은 화면이 연다 · 남은 수량이 없거나 마감된 줄은 고를 수 없다
     - 기간 칸은 없다 — 오래된 미계획 · 미지시 수주도 다 보여야 한다
     - reload() : 조건 · 페이지 그대로 다시 -->
<template>
    <div class="flex flex-col flex-1 min-h-0">
        <div v-if="canWrite" class="flex items-center gap-1 pb-2 shrink-0">
            <BaseButton size="sm" variant="primary" :disabled="!checked.length" @click="emit('pick', checked)">{{ T.button }}</BaseButton>
            <span class="text-xs text-gray-400 ml-1">행을 누르거나 체크해 [{{ T.button }}] — 그 수주 품목이 담긴 등록 창이 열립니다.</span>
        </div>
        <SearchBar :model-value="search" :fields="FIELDS" :loading="loading" :blank="blank" :url-keyword="false" @search="loadFirstPage">
            <BaseSelect v-model="search.state" :options="T.states" class="w-40" />
        </SearchBar>
        <div class="flex-1 min-w-0 flex flex-col border border-gray-200 overflow-hidden">
            <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                <span class="text-sm font-semibold text-gray-600">수주 목록 · <span class="text-xs text-gray-400">{{ paging.total.toLocaleString() }} 건</span></span>
                <div class="flex items-center gap-1.5">
                    <GridSettingButton :grid="grid" />
                    <ExcelExportButton :rows="exportRows" :columns="columns" :grid="grid" :filename="T.file" />
                </div>
            </div>
            <div class="flex-1 min-h-0 flex flex-col">
                <DataGrid ref="grid" :loading="loading" setting-key="order_board" class="flex-1" :data="rows" :columns="columns"
                    :options="canWrite ? { rowHeaders: 'checkbox' } : {}" :pagination="paging" :empty-text="T.empty"
                    @row-click="onRowClick" @select="sel => checked = sel.filter(r => r.can_pick)" @page="onPage" @sort="onSort" />
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive } from 'vue';
import { route } from 'ziggy-js';
import DataGrid from '@core/Components/Common/DataGrid.vue';
import GridSettingButton from '@core/Components/Common/GridSettingButton.vue';
import ExcelExportButton from '@core/Components/Common/ExcelExportButton.vue';
import SearchBar from '@core/Components/Common/SearchBar.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import { BOARD_ROUTES } from '@core/Components/Production/orderLineBoard';
import { COLORS } from '@core/Utils/colors';
import { todayYmd } from '@core/Utils/calendar';
import { fmtNum, itemLabel } from '@core/Utils/format';
import { escapeHtml } from '@core/Utils/gridTree';
import { useToast } from '@core/Composables/useToast';

const props = defineProps({
    kind:     { type: String,  required: true },   // plan · workOrder
    canWrite: { type: Boolean, default: false },
});
const emit = defineEmits(['pick']);
const { showFlash } = useToast();

const isPlan = props.kind === 'plan';
const T = isPlan
    ? { button: '계획 등록', file: '수주목록_생산계획', empty: '조건에 맞는 수주 품목이 없습니다.', done: '계획 완료', direct: '바로 지시', none: '미계획', part: '일부 계획',
        states: [{ value: 'OPEN', label: '미계획' }, { value: 'DONE', label: '계획 완료' }, { value: '', label: '전체' }] }
    : { button: '작업지시 등록', file: '수주목록_작업지시', empty: '조건에 맞는 수주 품목이 없습니다.', done: '지시 완료', none: '미작업지시', part: '일부 지시',
        states: [{ value: 'OPEN', label: '미작업지시' }, { value: 'DONE', label: '지시 완료' }, { value: '', label: '전체' }] };
const FIELDS = [{ value: 'order_no', label: '수주번호' }, { value: 'partner_name', label: '고객사' }, { value: 'item_code', label: '품번' }, { value: 'item_name', label: '품명' }];
const blank  = () => ({ state: 'OPEN' });
const search = reactive({ keyword: '', search_field: '', ...blank() });

const stateText = (r) => r.state === 'DONE' ? (isPlan && !r.planned_qty ? T.direct : T.done) : r.state === 'PART' ? T.part : r.state === 'CLOSED' ? '마감' : T.none;
const STATE_COLOR = { NONE: COLORS.red600, PART: COLORS.amber600, DONE: COLORS.blue600, CLOSED: COLORS.gray400 };
const CLS  = 'cursor-pointer';
const unit = (v, r) => escapeHtml(`${fmtNum(v)} ${r.spec_unit ?? ''}`.trim());
const some = (v, r) => v > 0 ? unit(v, r) : `<span style="color:${COLORS.gray400}">-</span>`;
const columns = [
    { header: '수주번호', name: 'order_no', width: 180, sortable: true, className: CLS,
      formatter: ({ row }) => `${escapeHtml(row.order_no)} - ${row.line_no}` + (row.is_repair ? ` <span style="color:${COLORS.amber700};font-size:11px">현물수정</span>` : '') },
    { header: '수주일', name: 'order_date', width: 100, align: 'center', sortable: true, className: CLS },
    { header: '고객사', name: 'partner_name', width: 150, sortable: true, className: CLS, escapeHTML: true },
    { header: '품목', name: 'item_code', minWidth: 220, sortable: true, className: CLS, formatter: ({ row }) => escapeHtml(itemLabel(row)) },
    { header: '규격', name: 'item_spec', width: 110, className: CLS, escapeHTML: true },
    { header: '납품일', name: 'due_date', width: 100, align: 'center', sortable: true, className: CLS,
      formatter: ({ row }) => row.due_date && row.can_pick && row.due_date < todayYmd() ? `<span style="color:${COLORS.red600};font-weight:600">${row.due_date}</span>` : (row.due_date ?? '') },
    { header: '수주 수량', name: 'order_qty', width: 100, align: 'right', className: CLS, formatter: ({ row }) => unit(row.order_qty, row) },
    { header: '계획', name: 'planned_qty', width: 100, align: 'right', className: CLS, formatter: ({ row }) => some(row.planned_qty, row) },
    { header: '지시', name: 'directed_qty', width: 100, align: 'right', className: CLS, formatter: ({ row }) => some(row.directed_qty, row) },
    { header: isPlan ? '미계획 수량' : '미지시 수량', name: 'remain_qty', width: 110, align: 'right', className: CLS,
      formatter: ({ row }) => row.remain_qty > 0 ? `<span style="font-weight:600">${unit(row.remain_qty, row)}</span>` : some(0, row) },
    { header: '계획번호', name: 'plan_nos', width: 140, className: CLS, escapeHTML: true },
    { header: '상태', name: 'state', width: 90, align: 'center', className: CLS,
      formatter: ({ row }) => `<span style="color:${STATE_COLOR[row.state]};font-weight:600">${stateText(row)}</span>` },
];

const grid    = ref(null);
const rows    = ref([]);
const checked = ref([]);
const loading = ref(false);
const paging  = reactive({ page: 1, perPage: 50, total: 0 });
const sort    = reactive({ key: '', dir: '' });

function params(extra) {
    const p = { ...search, ...extra };
    if (sort.key) Object.assign(p, { sort: sort.key, dir: sort.dir });
    return Object.fromEntries(Object.entries(p).filter(([, v]) => v !== '' && v !== null && v !== undefined));
}
async function load() {
    loading.value = true;
    try {
        const get = () => window.axios.get(route(BOARD_ROUTES[props.kind]), { params: params({ page: paging.page, perPage: paging.perPage }) });
        let { data } = await get();
        // 등록한 줄이 빠져 마지막 페이지가 비면 앞 페이지로
        const last = Math.max(1, Math.ceil((data.total ?? 0) / paging.perPage));
        if (paging.page > last) { paging.page = last; ({ data } = await get()); }
        rows.value    = (data.rows ?? []).map(r => r.can_pick ? r : { ...r, _attributes: { checkDisabled: true } });
        checked.value = [];
        paging.total  = data.total ?? 0;
        paging.page   = data.page ?? 1;
    } catch (e) {
        showFlash(e.response?.status === 422 ? Object.values(e.response.data.errors ?? {}).flat()[0] : '수주 목록을 불러오지 못했습니다.', true);
    } finally {
        loading.value = false;
    }
}
async function exportRows() {
    const { data } = await window.axios.get(route(BOARD_ROUTES[props.kind]), { params: params({ export: 1 }) });
    return data.rows ?? [];
}
function loadFirstPage() { paging.page = 1; load(); }
function onPage({ page, perPage }) { Object.assign(paging, { page, perPage }); load(); }
function onSort({ key, dir }) { Object.assign(sort, { key, dir }); loadFirstPage(); }
function onRowClick(row) {
    if (!props.canWrite) return;
    if (!row.can_pick) { showFlash(`${row.order_no} - ${row.line_no} : ${row.state === 'CLOSED' ? '마감된 수주 품목입니다.' : `${stateText(row)}된 수주 품목입니다.`}`, true); return; }
    emit('pick', [row]);
}
// 처음 조회는 검색바가 한 번 쏜다 ( auto-search )
defineExpose({ reload: load });
</script>
