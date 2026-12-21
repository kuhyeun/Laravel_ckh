<!-- 작업지시 ( PRD-02 ) / 생산관리 > 작업지시 — docs/screens/50-생산.md §2 · "1단계 보완" B-3
     - 검색 : 공통 검색바 — 기간( 착수 예정 / 생산 기한 ) + 검색어( 지시번호 · 품번 · 품명 · LOT · 수주번호 ) + 출처 + 상태( 기본 진행 중 )
     - 목록 : 지시서 행 아래 품목 줄 펼침 ( 줄이 하나면 그 줄 값을 지시서 행에 바로 ). 서버 페이징은 지시서 단위
     - 행 클릭 → 지시서 수정 모달( WorkOrderForm — 품목 줄을 누르면 그 줄이 선택된 채로 ) / [+ 등록] → 빈 모달
     - 체크( 지시서 ) → [취소] : 모든 줄이 대기인 지시서만 ( 줄 하나 취소는 지시서 창의 [줄 취소] )
     - [생산계획표] ( 11-19 · 정책 production.plan_sheet ) : 단추 줄 끝 — 설비별 · 날짜별 계획 보기 · 인쇄( A4 가로 · ProductionPlanSheet )
     - [수주 목록] 탭 ( 12-16 · OrderLineBoard ) : 수주 품목 한 줄씩 · 기본 = 미작업지시 · 누르거나 체크하면 그 품목이 담긴 작업지시서 등록 창 ( 계획이 있으면 그 계획에 이어진 줄로 ) -->
<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">
        <PageTabs :tabs="PAGE_TABS" :model-value="pageTab" @update:model-value="openTab">
            <template #label="{ tab: t }">
                {{ t.label }}
                <span v-if="t.key === 'orders' && openCount" class="ml-1 px-1.5 rounded-full bg-blue-50 text-blue-700 text-xs font-semibold">{{ openCount }}</span>
            </template>
        </PageTabs>
        <OrderLineBoard v-if="boardOpened" v-show="pageTab === 'orders'" ref="board" kind="workOrder" :can-write="canWrite" @pick="openFromOrders" />

        <div v-show="pageTab === 'main'" class="flex flex-col flex-1 min-h-0">
        <div class="flex items-center gap-1 pb-2 shrink-0">
            <BaseButton v-if="canWrite" size="sm" variant="primary" @click="openModal(null)">+ 등록</BaseButton>
            <BaseButton v-if="canDelete" size="sm" variant="danger" :disabled="!checkedRows.length || busy" @click="cancelChecked">취소</BaseButton>
            <BaseButton v-if="planSheetOn" size="sm" variant="secondary" @click="openPlanSheet">생산계획표</BaseButton>
            <!-- 공정흐름표 ( 11-26 ) — 고른 작업지시서의 작업지시마다 한 장 · 작업지시 · 공정 QR / 바코드 -->
            <BaseButton size="sm" variant="secondary" :disabled="!checkedRows.length" @click="openFlowSheet">공정흐름표</BaseButton>
        </div>

        <SearchBar
            :model-value="search"
            :date-bases="DATE_BASES"
            :fields="SEARCH_FIELDS"
            :loading="loading"
            :blank="blankFilters"
            @search="loadFirstPage"
        >
            <BaseSelect v-model="search.source" :options="SOURCE_FILTER" class="w-32" />
            <BaseSelect v-model="search.status" :options="WO_STATUS_FILTER" class="w-44" />
        </SearchBar>

        <div class="flex-1 min-w-0 flex flex-col border border-gray-200 overflow-hidden">
            <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                <span class="text-sm font-semibold text-gray-600">작업지시 목록 · <span class="text-xs text-gray-400">{{ paging.total.toLocaleString() }} 건</span></span>
                <div class="flex items-center gap-1.5">
                    <GridSettingButton :grid="mainGrid" />
                    <ExcelExportButton :rows="exportRows" :columns="columns" :grid="mainGrid" filename="작업지시목록" />
                </div>
            </div>
            <div class="flex-1 min-h-0 flex flex-col">
                <DataGrid
                    ref="mainGrid"
                    :loading="loading"
                    setting-key="main"
                    class="flex-1"
                    :data="rows"
                    :columns="columns"
                    :options="gridOptions"
                    :pagination="paging"
                    empty-text="조건에 맞는 작업지시가 없습니다."
                    @row-click="onRowClick"
                    @select="sel => checkedRows = sel.filter(r => !r.is_line)"
                    @page="onPage"
                    @sort="onSort"
                />
            </div>
        </div>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive, computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import AppLayout from '@core/Layouts/AppLayout.vue';
import DataGrid from '@core/Components/Common/DataGrid.vue';
import { ditto, escapeHtml, fillHead } from '@core/Utils/gridTree';
import ExcelExportButton from '@core/Components/Common/ExcelExportButton.vue';
import GridSettingButton from '@core/Components/Common/GridSettingButton.vue';
import PageTabs from '@core/Components/Common/PageTabs.vue';
import OrderLineBoard from '@core/Components/Production/OrderLineBoard.vue';
import SearchBar from '@core/Components/Common/SearchBar.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import WorkOrderForm from '@core/Components/Production/WorkOrderForm.vue';
import WorkOrderDateLogModal from '@core/Components/Production/WorkOrderDateLogModal.vue';
import ProductionPlanSheet from '@core/Components/Production/ProductionPlanSheet.vue';
import WoFlowPreview from '@core/Components/Production/WoFlowPreview.vue';
import { openOrderCount, workOrderPrefill } from '@core/Components/Production/orderLineBoard';
import { useModalStore } from '@core/Stores/modalStore';
import { showAlert } from '@core/Utils/message';
import { WO_SOURCES, WO_STATUS_FILTER, woSourceLabel, woStatusLabel, woStatusColor } from '@core/Components/Production/productionCodes';
import { COLORS } from '@core/Utils/colors';
import { useToast } from '@core/Composables/useToast';
import { fmtNum } from '@core/Utils/format';

defineOptions({ layout: AppLayout });
const mainGrid = ref(null);   // 메인 그리드 — 열 설정( 사용자별 ) · 엑셀이 그 설정을 따른다

const modalStore = useModalStore();
// 공정흐름표 ( 11-26 ) — 고정 배치 ( WoFlowPreview · QR 양식 / 바코드 양식 )
function openFlowSheet() {
    const ids = checkedRows.value.map(r => r.sheet_idx);
    modalStore.open(WoFlowPreview, { modalTitle: `공정흐름표 ( 작업지시서 ${ids.length}건 )`, routeName: 'production.workOrder.flowSheets', ids }, { size: 'xl' });
}
const page      = usePage();
const menuCode  = page.props.menuCode;
const myPerm    = computed(() => page.props.permissions?.[menuCode] ?? {});
const canWrite  = computed(() => myPerm.value.can_write  === true);
const canDelete = computed(() => myPerm.value.can_delete === true);

const DATE_BASES = [
    { value: 'start_date', label: '착수 예정' },
    { value: 'due_date',   label: '생산 기한' },
];
const SOURCE_FILTER = [{ value: '', label: '사용처 전체' }, ...WO_SOURCES];
// 검색 조건 ( 서버 WorkOrderController applyKeyword 의 키 — 통합검색은 SearchBar 가 붙인다 )
const SEARCH_FIELDS = [
    { value: 'wo_no',     label: '지시번호' },
    { value: 'item_code', label: '품번' },
    { value: 'item_name', label: '품명' },
    { value: 'lot_no',    label: 'LOT' },
    { value: 'order_no',  label: '수주번호' },
];
// 거르기 기본값 — 처음 값 · [초기화] 같이 ( 스타일 가이드 §3 ) · 상태 = 취소 제외 ( 취소된 지시는 지우지 않고 숨긴다 — 11-10 )
const blankFilters = () => ({ source: '', status: 'ACTIVE' });
const search = reactive({ date_basis: 'start_date', from: '', to: '', keyword: '', ...blankFilters() });

const todayStr = () => { const d = new Date(); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`; };

// 지시서 행 아래 품목 줄 ( 줄이 하나인 지시서는 펼침 없이 그 줄 값을 지시서 행에 )
const gridOptions = {
    rowHeaders: 'checkbox',
    treeColumnOptions: { name: 'sheet_no', useIcon: false, useCascadingCheckbox: false },
};

const columns = [
    { header: '지시번호', name: 'sheet_no', width: 200, sortable: true, className: 'cursor-pointer' },
    { header: '사용처', name: 'source', width: 60, align: 'center', className: 'cursor-pointer', formatter: ({ value, row }) => row.rework ? (row.rework === 'REWORK' ? '재작업' : '재생산') : value ? woSourceLabel(value) : '' },
    { header: '품목', name: 'item_label', minWidth: 200, sortable: true, className: 'cursor-pointer', escapeHTML: true },
    { header: '규격', name: 'item_spec', width: 110, sortable: true, className: 'cursor-pointer', escapeHTML: true },
    { header: '재질', name: 'item_material', width: 90, sortable: true, className: 'cursor-pointer', escapeHTML: true },
    { header: '수량', name: 'target_qty', width: 100, align: 'right', className: 'cursor-pointer', formatter: ({ row }) => row.target_qty === undefined || row.target_qty === null ? '' : `${fmtNum(row.target_qty)} ${row.spec_unit ?? ''}` },
    { header: 'LOT', name: 'lot_no', width: 160, className: 'cursor-pointer', escapeHTML: true },
    { header: '착수 예정', name: 'start_date', width: 100, align: 'center', sortable: true, className: 'cursor-pointer', formatter: ditto(r => r.start_date ?? '') },
    { header: '생산 기한', name: 'due_date', width: 140, align: 'center', sortable: true, className: 'cursor-pointer',
      formatter: ditto(r => (r.due_date && ['WAIT', 'RUN'].includes(r.status) && r.due_date < todayStr() ? `<span style="color:${COLORS.red600}">${r.due_date}</span>` : (r.due_date ?? ''))
          // 날짜를 바꾼 적이 있으면 「변경 N」 ( 11-27 · 누르면 날짜 변경 이력 )
          + (r.date_changes > 0 ? ` <span style="color:${COLORS.amber700};font-size:11px;text-decoration:underline" title="착수 예정일 · 생산 기한 변경 이력">변경 ${r.date_changes}</span>` : '')) },
    { header: '담당', name: 'manager', width: 80, align: 'center', className: 'cursor-pointer', formatter: ditto(r => escapeHtml(r.manager)) },
    { header: '수주', name: 'order_summary', width: 140, className: 'cursor-pointer', escapeHTML: true },
    { header: '공정', name: 'ops_count', width: 60, align: 'center', className: 'cursor-pointer', formatter: ({ row }) => row.ops_count === undefined || row.ops_count === null ? '' : `${row.done_ops_count}/${row.ops_count}` },
    { header: '상태', name: 'status', width: 70, align: 'center', className: 'cursor-pointer',
      formatter: ({ value }) => `<span style="color:${woStatusColor(value)};font-weight:600">${woStatusLabel(value)}</span>` },
];

// 품목 줄( 펼침 )은 체크하지 않는다 — 지시서 단위로 취소
const toGridRows = (list) => list.map(r => ({
    ...r,
    _children: (r._children ?? []).map(c => ({ ...c, is_line: true, _attributes: { checkDisabled: true } })),
}));

const rows        = ref([]);
const loading     = ref(false);
const busy        = ref(false);
const checkedRows = ref([]);
const paging      = reactive({ page: 1, perPage: 50, total: 0 });
const sort        = reactive({ key: '', dir: '' });

const { showFlash } = useToast();   // 화면 알림 = Toast ( style-guide §7 )

async function load() {
    loading.value = true;
    try {
        const p = { ...search, page: paging.page, perPage: paging.perPage };
        if (sort.key) Object.assign(p, { sort: sort.key, dir: sort.dir });
        const params = Object.fromEntries(Object.entries(p).filter(([, v]) => v !== '' && v !== null));
        const { data } = await window.axios.get(route('production.workOrder.list'), { params });
        rows.value   = toGridRows(data.rows ?? []);
        paging.total = data.total ?? 0;
        paging.page  = data.page ?? 1;
    } catch (e) {
        showFlash('작업지시 목록을 불러오지 못했습니다.', true);
    } finally {
        loading.value = false;
    }
}
// 엑셀 : 지금 조건 전체 ( export=1 — 페이지와 상관없이 )
async function exportRows() {
    const p = { ...search, export: 1 };
    if (sort.key) Object.assign(p, { sort: sort.key, dir: sort.dir });
    const params = Object.fromEntries(Object.entries(p).filter(([, v]) => v !== '' && v !== null));
    const { data } = await window.axios.get(route('production.workOrder.list'), { params });
    return fillHead(toGridRows(data.rows ?? []), ['start_date', 'due_date', 'manager']);   // 트리 : 머리 + 줄 ( 줄에 머리 값을 채운다 )
}
function loadFirstPage() { paging.page = 1; load(); }
function onPage({ page: p, perPage }) { paging.page = p; paging.perPage = perPage; load(); }
function onSort({ key, dir }) { sort.key = key; sort.dir = dir; loadFirstPage(); }

// 지시서 행 → 그 지시서 / 품목 줄 행 → 그 줄이 선택된 지시서
// 생산 기한 칸의 「변경 N」 ( 머리 행 ) → 날짜 변경 이력 · 그 밖 → 작업지시 창 ( 11-27 )
function onRowClick(row, col) {
    if (col === 'due_date' && !row?.is_line && row?.date_changes > 0) {
        modalStore.open(WorkOrderDateLogModal, { modalTitle: `날짜 변경 이력 [ ${row.sheet_no} ]`, sheetIdx: row.sheet_idx }, { size: 'lg' });
        return;
    }
    openModal(row);
}

// ---- [수주 목록] 탭 ( 12-16 ) — 처음 열 때 불러오고 그 뒤로는 숨겨 둔다 · 탭을 옮기면 옮겨 간 쪽을 다시 불러온다 ----
const PAGE_TABS   = [{ key: 'main', label: '작업지시' }, { key: 'orders', label: '수주 목록' }];
const pageTab     = ref('main');
const boardOpened = ref(false);
const board       = ref(null);
const openCount   = ref(0);   // 미작업지시 수주 품목 수
async function loadOpenCount() { openCount.value = await openOrderCount('workOrder'); }
loadOpenCount();
function openTab(key) {
    pageTab.value = key;
    if (key === 'main') load();
    else if (boardOpened.value) board.value?.reload();
    else boardOpened.value = true;
    loadOpenCount();
}
// 저장 · 삭제 뒤 : 화면 목록 + 수주 목록 + 탭 숫자
function reloadAll() {
    load();
    if (boardOpened.value) board.value?.reload();
    loadOpenCount();
}
// 고른 수주 품목 → 작업지시서 등록 창
function openFromOrders(list) { openModal(null, workOrderPrefill(list)); }

function openModal(row, prefill = null) {
    const sheetNo = row ? (row.is_line ? row.sheet_no.replace(/-\d+$/, '') : row.sheet_no) : '';
    modalStore.open(
        WorkOrderForm,
        {
            order: row ? { sheet_idx: row.sheet_idx, work_order_idx: row.is_line ? row.work_order_idx : null } : null,
            prefill,
            canWrite: canWrite.value,
            canDelete: canDelete.value,
            onSaved: (saved, warnings = [], opts = {}) => {
                if (opts.silent) { load(); return; }   // 날짜 수정 : 알림은 수정 창이 띄웠다 ( 11-25 )
                const base = saved.canceled ? `${saved.sheet_no} 를 취소했습니다.`
                    : saved.canceled_line ? `품목 ${saved.canceled_line}개를 취소했습니다.`
                    : `${saved.sheet_no} ${row ? '수정' : '등록'}되었습니다.${saved.lines ? ` 품목 ${saved.lines.length}개` : ''}`;
                showFlash(warnings.length ? `${base} ⚠ ${warnings.join(' / ')}` : base);
                reloadAll();
            },
            modalTitle: row ? `작업지시서 [ ${sheetNo} ]` : '작업지시서 등록',
        },
        { size: 'xl', closeOnClickOutside: false }
    );
}

async function cancelChecked() {
    const target = checkedRows.value.filter(r => r.status === 'WAIT');
    if (!target.length) {
        showFlash('취소할 수 있는 지시서( 모든 품목이 대기 )가 없습니다.', true);
        return;
    }
    const names = target.slice(0, 3).map(r => r.sheet_no).join(', ') + (target.length > 3 ? ` 외 ${target.length - 3}건` : '');
    const r = await showAlert('작업지시서 취소', `${target.length}건( ${names} )의 품목 전부를 취소합니다.`, 'warning', 'confirm');
    if (!r.isConfirmed) return;
    busy.value = true;
    try {
        const { data } = await window.axios.post(route('production.workOrder.cancel'), { sheet_idxs: target.map(x => x.sheet_idx) });
        showFlash(`${data.canceled}건을 취소했습니다.`);
        reloadAll();
    } catch (e) {
        const s = e.response?.status;
        showFlash(s === 422 ? Object.values(e.response.data.errors ?? {}).flat().join(' / ') : s === 403 ? '권한이 없습니다.' : '취소하지 못했습니다.', true);
    } finally {
        busy.value = false;
    }
}

// ---- 생산계획표 ( 11-19 ) — 시스템 설정에서 켰을 때만 단추 ----
const planSheetOn = ref(false);
window.axios.get(route('production.workOrder.planSheet')).then(({ data }) => { planSheetOn.value = data.enabled === true; }).catch(() => {});
function openPlanSheet() {
    modalStore.open(ProductionPlanSheet, { modalTitle: '생산계획표' }, { size: 'full' });
}
</script>
