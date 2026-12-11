<!-- 절단관리 ( 3013 · 12-02 ) / 자재관리 > 절단관리 — 기능 스위치 「절단 관리 사용」( feature.cutting )을 켜야 메뉴가 보인다
     - 목록 : 절단 한 건 = 머리 행( 자른 LOT · 자른 수량 · 결과 요약 ) + 펼치면 결과 줄( 품목 · 새 LOT · 수량 · 절단 치수 · 창고 )
     - [+ 절단 등록] ( 쓰기 권한 ) → StockCutForm · 행 클릭 → 취소 ( 삭제 권한 · 결과 LOT 을 아직 안 썼을 때 )
     - 결과 LOT 라벨은 물품표 메뉴에서 ( 절단으로 생긴 LOT 도 나온다 ) -->
<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">
        <div class="flex items-center gap-2 pb-2 shrink-0">
            <BaseButton v-if="canWrite" size="sm" variant="primary" @click="openForm">+ 절단 등록</BaseButton>
            <span class="text-xs text-gray-400">자재 LOT 을 잘라 결과 품목마다 새 LOT 으로 남깁니다{{ canDelete ? ' · 행을 누르면 취소할 수 있습니다' : '' }} · 결과 LOT 라벨은 물품표에서</span>
        </div>

        <SearchBar :model-value="search" :date-bases="DATE_BASES" :fields="SEARCH_FIELDS" :loading="loading" :blank="blankFilters" @search="loadFirstPage">
            <BaseSelect v-model="search.status" :options="STATUS_OPTIONS" class="w-28" />
        </SearchBar>

        <div class="flex-1 min-w-0 min-h-0 flex flex-col border border-gray-200 overflow-hidden">
            <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                <span class="text-sm font-semibold text-gray-600">절단 이력 · <span class="text-xs text-gray-400">{{ paging.total.toLocaleString() }} 건</span></span>
                <div class="flex items-center gap-1.5">
                    <GridSettingButton :grid="grid" />
                    <ExcelExportButton :rows="exportRows" :columns="columns" :grid="grid" filename="절단이력" />
                </div>
            </div>
            <div class="flex-1 min-h-0 flex flex-col">
                <DataGrid ref="grid" :loading="loading" setting-key="list" class="flex-1" :data="rows" :columns="columns" :options="GRID_OPTIONS"
                    :pagination="paging" empty-text="조건에 맞는 절단이 없습니다." @row-click="onRowClick" @page="onPage" @sort="onSort" />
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
import GridSettingButton from '@core/Components/Common/GridSettingButton.vue';
import SearchBar from '@core/Components/Common/SearchBar.vue';
import ExcelExportButton from '@core/Components/Common/ExcelExportButton.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import StockCutForm from '@core/Components/Stock/StockCutForm.vue';
import { useModalStore } from '@core/Stores/modalStore';
import { useToast, failMsg } from '@core/Composables/useToast';
import { showAlert } from '@core/Utils/message';
import { fmtNum } from '@core/Utils/format';
import { escapeHtml, ditto, pick, fillHead } from '@core/Utils/gridTree';
import { COLORS } from '@core/Utils/colors';

defineOptions({ layout: AppLayout });
const { showFlash } = useToast();
const modalStore = useModalStore();
const page = usePage();
const myPerm    = computed(() => page.props.permissions?.[page.props.menuCode] ?? {});
const canWrite  = computed(() => myPerm.value.can_write === true);
const canDelete = computed(() => myPerm.value.can_delete === true);

const DATE_BASES    = [{ value: 'occurred_at', label: '절단 일시' }];
const SEARCH_FIELDS = [
    { value: 'txn_no',    label: '절단번호' },
    { value: 'lot_no',    label: 'LOT' },
    { value: 'item_code', label: '품번' },
    { value: 'item_name', label: '품명' },
    { value: 'cut_spec',  label: '절단 치수' },
];
const STATUS_OPTIONS = [{ value: '', label: '상태 전체' }, { value: 'DONE', label: '완료' }, { value: 'CANCELED', label: '취소' }];
const blankFilters = () => ({ status: '' });
const search = reactive({ date_basis: 'occurred_at', from: '', to: '', keyword: '', search_field: '', ...blankFilters() });
const grid = ref(null);

const GRID_OPTIONS = { treeColumnOptions: { name: 'txn_no', useIcon: false, useCascadingCheckbox: false } };
const qtyText = (v, u) => v === null || v === undefined ? '' : `${fmtNum(v)}${u ? ' ' + escapeHtml(u) : ''}`;
const HEAD_FIELDS = ['txn_no', 'occurred_at', 'src_item', 'src_spec', 'src_lot_no', 'src_qty', 'src_unit', 'user_name', 'status'];
const columns = [
    { header: '절단번호', name: 'txn_no', width: 160, sortable: true, className: 'cursor-pointer',
      formatter: ({ row }) => escapeHtml(row.is_line ? `${row.txn_no} - ${row.line_no - 1}` : row.txn_no) },
    { header: '절단 일시', name: 'occurred_at', width: 130, align: 'center', sortable: true, className: 'cursor-pointer', formatter: ditto(r => escapeHtml(r.occurred_at)) },
    { header: '자른 품목', name: 'src_item', minWidth: 170, className: 'cursor-pointer', formatter: ditto(r => escapeHtml(r.src_item)) },
    { header: '자른 LOT', name: 'src_lot_no', width: 150, className: 'cursor-pointer', formatter: ditto(r => escapeHtml(r.src_lot_no)) },
    { header: '자른 수량', name: 'src_qty', width: 90, align: 'right', className: 'cursor-pointer', formatter: ditto(r => qtyText(r.src_qty, r.src_unit)) },
    { header: '결과 품목', name: 'item_summary', minWidth: 170, className: 'cursor-pointer', formatter: ({ row }) => escapeHtml(row.item_summary) },
    { header: '절단 치수', name: 'cut_spec', width: 140, className: 'cursor-pointer', formatter: ({ row }) => escapeHtml(row.cut_spec ?? '') },
    { header: '결과 수량', name: 'qty', width: 90, align: 'right', className: 'cursor-pointer', formatter: pick(r => `${r.out_count}건`, r => qtyText(r.qty, r.spec_unit)) },
    { header: '결과 LOT', name: 'lot_no', width: 150, className: 'cursor-pointer', formatter: pick(() => '', r => escapeHtml(r.lot_no)) },
    { header: '창고', name: 'warehouse_name', width: 90, className: 'cursor-pointer', formatter: pick(() => '', r => escapeHtml(r.warehouse_name)) },
    // { header: '메모', name: 'remark', minWidth: 100, className: 'cursor-pointer', formatter: pick(r => escapeHtml(r.remark ?? ''), r => escapeHtml(r.line_remark ?? '')) },
    { header: '작업자', name: 'user_name', width: 80, className: 'cursor-pointer', formatter: ditto(r => escapeHtml(r.user_name ?? '')) },
    { header: '상태', name: 'status', width: 60, align: 'center', className: 'cursor-pointer',
      formatter: ({ row }) => row.status === 'CANCELED' ? `<span style="color:${COLORS.gray400}">취소</span>` : `<span style="color:${COLORS.green600};font-weight:600">완료</span>` },
];

const rows    = ref([]);
const loading = ref(false);
const paging  = reactive({ page: 1, perPage: 50, total: 0 });
const sort    = reactive({ key: '', dir: '' });

function params(extra = {}) {
    const p = { ...search, ...extra };
    delete p.date_basis;
    if (sort.key) Object.assign(p, { sort: sort.key, dir: sort.dir });
    return Object.fromEntries(Object.entries(p).filter(([, v]) => v !== '' && v !== null && v !== undefined));
}
async function load() {
    loading.value = true;
    try {
        const { data } = await window.axios.get(route('stock.cut.list'), { params: params({ page: paging.page, perPage: paging.perPage }) });
        rows.value     = data.rows ?? [];
        paging.total   = data.total ?? 0;
        paging.page    = data.page ?? 1;
        paging.perPage = data.perPage ?? paging.perPage;
    } catch (e) {
        showFlash(e.response?.status === 422 ? Object.values(e.response.data.errors ?? {}).flat()[0] : failMsg(e), true);
    } finally {
        loading.value = false;
    }
}
function loadFirstPage() { paging.page = 1; load(); }
function onPage({ page: p, perPage }) { paging.page = p; paging.perPage = perPage; load(); }
function onSort({ key, dir }) { sort.key = key; sort.dir = dir; loadFirstPage(); }
// 엑셀 : 지금 조건 전체 · 결과 줄마다 한 행 ( 머리 값을 채운다 )
async function exportRows() {
    const { data } = await window.axios.get(route('stock.cut.list'), { params: params({ export: 1 }) });
    return fillHead(data.rows ?? [], HEAD_FIELDS);
}

function openForm() {
    modalStore.open(StockCutForm, {
        modalTitle: '절단 등록',
        onSaved: (r, warnings = []) => {
            const base = `${r.txn_no} 절단을 등록했습니다. ( 결과 LOT ${r.lot_idxs?.length ?? 0}개 — 라벨은 물품표에서 )`;
            showFlash(warnings.length ? `${base} ⚠ ${warnings.join(' / ')}` : base);
            loadFirstPage();
        },
    }, { size: 'xl', closeOnClickOutside: false });
}

// 행 클릭 → 취소 ( 삭제 권한 · 완료된 절단 )
async function onRowClick(row) {
    if (!canDelete.value || row.status !== 'DONE') return;
    const r = await showAlert('절단 취소', `${row.txn_no}\n자른 LOT 재고를 되돌리고 결과 LOT 들의 재고를 뺍니다.\n결과 LOT 을 이미 썼으면 취소할 수 없습니다.`, 'warning', 'confirm');
    if (!r.isConfirmed) return;
    try {
        const { data } = await window.axios.post(route('stock.cut.cancel', row.stock_txn_idx));
        showFlash(data.message);
        load();
    } catch (e) {
        const status = e.response?.status;
        showFlash(status === 422 ? Object.values(e.response.data.errors ?? {}).flat().join(' / ') : status === 403 ? '권한이 없습니다.' : '취소하지 못했습니다.', true);
    }
}
</script>
