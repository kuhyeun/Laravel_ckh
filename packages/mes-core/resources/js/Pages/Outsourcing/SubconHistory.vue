<!-- 외주 이력관리 ( 14005 ) / 외주관리 > 외주 이력관리 — 조회만 ( 재공 이력과 같은 모양 )
     - 외주 출고 = −( 빨강 ) · 외주 입고 완료 = +( 파랑 · 합격분 ) — 불합격은 칸으로 · 취소된 출고 · 입고는 빼고 보여 준다
     - 오래된 것부터 위에서 아래로 · 행 클릭 → 그 자리에서 작업지시 창( 보기 전용 · 그 외주 공정을 골라 연다 · 12-30 ) — 품목 외주( 지시 없음 )는 열지 않는다 -->
<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">
        <SearchBar :model-value="search" :date-bases="DATE_BASES" :fields="SEARCH_FIELDS" :loading="loading" :blank="blankFilters" @search="loadFirstPage">
            <PartnerSelect v-model="search.partner_idx" :options="partners" all-label="외주처 전체" class="w-40" />
        </SearchBar>

        <div class="flex-1 min-w-0 min-h-0 flex flex-col border border-gray-200 overflow-hidden">
            <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                <span class="text-sm font-semibold text-gray-600">외주 이력 · <span class="text-xs text-gray-400">{{ paging.total.toLocaleString() }}건 · 출고 − · 입고 +( 합격분 )</span></span>
                <div class="flex items-center gap-1.5">
                    <GridSettingButton :grid="grid" />
                    <ExcelExportButton :rows="exportRows" :columns="columns" :grid="grid" filename="외주이력" />
                </div>
            </div>
            <div class="flex-1 min-h-0 flex flex-col">
                <DataGrid ref="grid" :loading="loading" setting-key="list" class="flex-1" :data="rows" :columns="columns"
                    :pagination="paging" empty-text="조건에 맞는 외주 이력이 없습니다." @row-click="openWo" @page="onPage" @sort="onSort" />
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive, onMounted } from 'vue';
import { route } from 'ziggy-js';
import AppLayout from '@core/Layouts/AppLayout.vue';
import DataGrid from '@core/Components/Common/DataGrid.vue';
import GridSettingButton from '@core/Components/Common/GridSettingButton.vue';
import SearchBar from '@core/Components/Common/SearchBar.vue';
import ExcelExportButton from '@core/Components/Common/ExcelExportButton.vue';
import PartnerSelect from '@core/Components/Common/PartnerSelect.vue';
import { useToast, failMsg } from '@core/Composables/useToast';
import { useLatest } from '@core/Composables/useLatest';
import { fmtNum, fmtQty, itemLabel } from '@core/Utils/format';
import { COLORS } from '@core/Utils/colors';
import { useModalStore } from '@core/Stores/modalStore';
import OpResultWoModal from '@core/Components/Production/OpResultWoModal.vue';

defineOptions({ layout: AppLayout });
const { showFlash } = useToast();

const DATE_BASES = [{ value: 'at', label: '일시' }];
const SEARCH_FIELDS = [{ value: 'wo_no', label: '지시번호' }, { value: 'item_code', label: '품번' }, { value: 'item_name', label: '품명' }];
const blankFilters = () => ({ partner_idx: '' });
const search = reactive({ date_basis: 'at', from: '', to: '', keyword: '', search_field: '', ...blankFilters() });
const grid = ref(null);
const partners = ref([]);
const opResultUrl = ref(null);   // 공정실적관리 주소 ( 권한이 있을 때만 — 작업지시 창을 열 수 있다 )

const columns = [
    { header: '일시', name: 'at', width: 130, align: 'center', sortable: true },
    { header: '구분', name: 'kind_label', width: 80, align: 'center' },
    { header: '번호', name: 'doc_no', width: 130 },
    { header: '외주처', name: 'partner_name', width: 130, escapeHTML: true },
    { header: '지시번호', name: 'wo_no', width: 150, formatter: ({ value }) => value ?? `<span style="color:${COLORS.violet}">품목 외주</span>` },   // 품목 외주 ( 11-26 ) = 지시 없음
    { header: '품목', name: 'item_code', minWidth: 160, sortable: true, escapeHTML: true, formatter: ({ row }) => itemLabel(row) },
    { header: '외주 공정', name: 'process_name', width: 100, escapeHTML: true },
    { header: '수량', name: 'move_qty', width: 100, align: 'right',
      formatter: ({ row, value }) => `<span style="color:${value < 0 ? COLORS.red600 : COLORS.blue700}">${value > 0 ? '+' : ''}${fmtQty(value, row.spec_unit)}</span>` },
    { header: '불합격', name: 'fail_qty', width: 80, align: 'right', formatter: ({ row, value }) => value ? fmtQty(value, row.spec_unit) : '0' },   // 단위 ( 11-30 )
    { header: '외주 금액', name: 'amount', width: 100, align: 'right', formatter: ({ row, value }) => row.kind === 'ISSUE' ? fmtNum(value, 0) : '0' },
];

const rows    = ref([]);
const loading = ref(false);
const paging  = reactive({ page: 1, perPage: 50, total: 0 });   // 서버 페이징 ( 전에는 기간을 넓히면 전부 내려받았다 )
const sort    = reactive({ key: '', dir: '' });

function params(extra = {}) {
    const p = { ...search, ...extra };
    delete p.date_basis;
    if (sort.key) Object.assign(p, { sort: sort.key, dir: sort.dir });
    return Object.fromEntries(Object.entries(p).filter(([, v]) => v !== '' && v !== null && v !== undefined));
}
const latest = useLatest();
async function load() {
    const isLatest = latest.begin();
    loading.value = true;
    try {
        const { data } = await window.axios.get(route('outsourcing.history.list'), { params: params({ page: paging.page, perPage: paging.perPage, _t: Date.now() }) });
        if (!isLatest()) return;
        rows.value   = (data.rows ?? []).map(markRow);
        paging.total = data.total ?? 0;
        paging.page  = data.page ?? 1;
    } catch (e) {
        if (isLatest()) showFlash(failMsg(e), true);
    } finally {
        if (isLatest()) loading.value = false;
    }
}
function loadFirstPage() { paging.page = 1; load(); }
function onPage({ page: p, perPage }) { paging.page = p; paging.perPage = perPage; load(); }
function onSort({ key, dir }) { sort.key = key; sort.dir = dir; loadFirstPage(); }
async function exportRows() {
    const { data } = await window.axios.get(route('outsourcing.history.list'), { params: params({ export: 1 }) });
    return data.rows ?? [];
}

// ---- 작업지시 창 ( 12-30 · 보기 전용 ) — 전에는 공정실적관리로 페이지를 옮겨 검색 조건이 사라지고 외주 공정도 골라지지 않았다 ----
const modalStore = useModalStore();
let woCtx = null;   // 공정실적 선택지 ( 처음 열 때 한 번 )
const canOpen = (row) => !!opResultUrl.value && !!row.work_order_idx;   // 품목 외주( 지시 없음 · 11-26 )는 열지 않는다
// 열 수 있는 줄만 손가락 커서 ( 권한 정보가 목록보다 늦게 오면 다시 칠한다 )
const markRow = (r) => ({ ...r, _attributes: canOpen(r) ? { className: { row: ['cursor-pointer'] } } : {} });
async function openWo(row) {
    if (!canOpen(row)) return;
    if (!woCtx) {
        try { woCtx = (await window.axios.get(route('production.opResult.formData'))).data; }
        catch (e) { showFlash(failMsg(e), true); return; }
    }
    modalStore.open(OpResultWoModal, {
        modalTitle: `공정 실적 [ ${row.wo_no} · ${itemLabel(row)} ] · 보기 전용`,
        woIdx: row.work_order_idx, ctx: woCtx, canWrite: false, canDelete: false, readOnly: true,
        focusOpIdx: row.work_order_op_idx ?? null,
    }, { size: 'full', closeOnClickOutside: false });
}

onMounted(async () => {
    try {
        const { data } = await window.axios.get(route('outsourcing.history.formData'));
        partners.value = data.partners ?? [];
        opResultUrl.value = data.op_result_url ?? null;
        if (opResultUrl.value) rows.value = rows.value.map(markRow);
    } catch (e) {
        showFlash('선택지를 불러오지 못했습니다.', true);
    }
});
</script>
