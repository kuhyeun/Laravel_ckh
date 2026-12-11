<!-- 현물수정관리 [현물 입고] 탭 ( 12-09 · 현물수정 재설계 2단계 )
     - 목록 = 현물 입고 전표( IN_REPAIR ) 한 건 한 줄 : 원래( 생산완료품이면 제품 · LOT · 창고 / 공정 중이면 지시 ) → 현물품 · LOT · 창고 · 수량
     - [+ 현물 입고] : RepairStockForm / 체크 → [입고 취소] ( 받은 현물이 그대로 남아 있을 때만 ) -->
<template>
    <div class="flex flex-col flex-1 min-h-0">
        <SearchBar :model-value="search" :date-bases="DATE_BASES" :fields="SEARCH_FIELDS" :loading="loading" :blank="blankFilters" :url-keyword="false" @search="loadFirstPage">
            <template #prepend>
                <BaseButton v-if="canWrite" size="sm" variant="primary" @click="openForm">+ 현물 입고</BaseButton>
                <BaseButton v-if="canWrite" size="sm" variant="danger" :disabled="!checkedRows.length || busy" @click="cancelChecked">입고 취소</BaseButton>
            </template>
            <BaseSelect v-model="search.mode" :options="MODE_OPTIONS" class="w-32" />
            <BaseSelect v-model="search.status" :options="STATUS_OPTIONS" class="w-28" />
        </SearchBar>

        <div class="flex-1 min-w-0 flex flex-col border border-gray-200 overflow-hidden">
            <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                <span class="text-sm font-semibold text-gray-600">현물 입고 목록 · <span class="text-xs text-gray-400">{{ paging.total.toLocaleString() }} 건</span></span>
                <div class="flex items-center gap-1.5">
                    <GridSettingButton :grid="grid" />
                    <ExcelExportButton layout="repair_stock.list" :rows="exportRows" :columns="exportColumns" filename="현물입고목록" />
                </div>
            </div>
            <div class="flex-1 min-h-0 flex flex-col">
                <DataGrid
                    ref="grid"
                    :loading="loading"
                    setting-key="repair_stock"
                    class="flex-1"
                    :data="rows"
                    :columns="columns"
                    :options="{ rowHeaders: 'checkbox' }"
                    :pagination="paging"
                    empty-text="조건에 맞는 현물 입고가 없습니다."
                    @select="sel => checkedRows = sel"
                    @page="onPage"
                    @sort="onSort"
                />
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive } from 'vue';
import { route } from 'ziggy-js';
import DataGrid from '@core/Components/Common/DataGrid.vue';
import GridSettingButton from '@core/Components/Common/GridSettingButton.vue';
import SearchBar from '@core/Components/Common/SearchBar.vue';
import ExcelExportButton from '@core/Components/Common/ExcelExportButton.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import RepairStockForm from '@core/Components/Order/RepairStockForm.vue';
import { useModalStore } from '@core/Stores/modalStore';
import { useToast } from '@core/Composables/useToast';
import { useListAction } from '@core/Composables/useListAction';
import { showAlert } from '@core/Utils/message';
import { COLORS } from '@core/Utils/colors';
import { fmtNum } from '@core/Utils/format';
import { escapeHtml, pickedText as pickedTextOf } from '@core/Utils/gridTree';

defineProps({
    canWrite: { type: Boolean, default: false },
});
const grid       = ref(null);
const modalStore = useModalStore();
const { showFlash } = useToast();

// ---- 검색 ----
const DATE_BASES = [{ value: 'occurred_at', label: '입고일' }];
const SEARCH_FIELDS = [
    { value: 'txn_no',    label: '전표 번호' },
    { value: 'item_code', label: '품번' },
    { value: 'item_name', label: '품명' },
    { value: 'lot_no',    label: 'LOT' },
];
const MODE_OPTIONS   = [{ value: '', label: '구분 전체' }, { value: 'STOCK', label: '재고 전환' }, { value: 'SHIPPED', label: '출하품 입고' }, { value: 'WIP', label: '공정 중 전환' }];
const STATUS_OPTIONS = [{ value: '', label: '상태 전체' }, { value: 'DONE', label: '완료' }, { value: 'CANCELED', label: '취소' }];
const blankFilters = () => ({ mode: '', status: '' });
const search = reactive({ date_basis: 'occurred_at', from: '', to: '', keyword: '', ...blankFilters() });

// ---- 그리드 ----
const num  = (v) => (v === null || v === undefined || v === '') ? '' : fmtNum(v);
const item = (code, name, spec) => code ? escapeHtml(`${code} [${name ?? ''}${spec ? ' · ' + spec : ''}]`) : '';
const columns = [
    { header: '전표 번호', name: 'txn_no', width: 130, sortable: true, escapeHTML: true },
    { header: '입고일', name: 'occurred_at', width: 130, align: 'center', sortable: true },
    { header: '구분', name: 'mode_label', width: 90, align: 'center', escapeHTML: true },
    { header: '원래 품목', name: 'from_item', minWidth: 200, formatter: ({ row }) => row.from_item ? item(row.from_item.item_code, row.from_item.item_name, row.from_item.item_spec) : '<span style="color:#9ca3af">( 출하품 )</span>' },
    { header: '원래 LOT · 지시', name: 'from_lot_no', width: 150, formatter: ({ row }) => escapeHtml(row.from_lot_no ?? row.wo_no ?? '') },
    { header: '원래 창고', name: 'from_warehouse', width: 100, escapeHTML: true },
    { header: '현물품', name: 'item_code', minWidth: 200, formatter: ({ row }) => item(row.item_code, row.item_name, row.item_spec) },
    { header: '현물 LOT', name: 'lot_no', width: 140, escapeHTML: true },
    { header: '받은 창고', name: 'warehouse_name', width: 100, escapeHTML: true },
    { header: '수량', name: 'qty', width: 90, align: 'right', formatter: ({ row }) => escapeHtml(`${num(row.qty)} ${row.spec_unit ?? ''}`) },
    { header: '고객사', name: 'partner_name', width: 120, escapeHTML: true },
    { header: '사유', name: 'remark', minWidth: 140, escapeHTML: true },
    { header: '등록자', name: 'creator_name', width: 80, align: 'center', escapeHTML: true },
    { header: '상태', name: 'status', width: 70, align: 'center',
      formatter: ({ row }) => row.status === 'CANCELED' ? `<span style="color:${COLORS.red600};font-weight:600">취소</span>` : '<span style="font-weight:600">완료</span>' },
];

const rows        = ref([]);
const loading     = ref(false);
const checkedRows = ref([]);
const paging      = reactive({ page: 1, perPage: 50, total: 0 });
const sort        = reactive({ key: '', dir: '' });
const { busy, run } = useListAction(load, { notFound: '현물 입고를 찾을 수 없습니다.' });

function params(extra = {}) {
    const { date_basis, ...rest } = search;   // 기간 기준은 입고일 하나
    const p = { ...rest, ...extra };
    if (sort.key) Object.assign(p, { sort: sort.key, dir: sort.dir });
    return Object.fromEntries(Object.entries(p).filter(([, v]) => v !== '' && v !== null && v !== undefined));
}
async function load() {
    loading.value = true;
    try {
        const { data } = await window.axios.get(route('order.repair.stock.list'), { params: params({ page: paging.page, perPage: paging.perPage }) });
        rows.value        = data.rows ?? [];
        checkedRows.value = [];
        paging.total   = data.total ?? 0;
        paging.page    = data.page ?? 1;
        paging.perPage = data.perPage ?? paging.perPage;
    } catch (e) {
        const msg = e.response?.status === 422 ? Object.values(e.response.data.errors ?? {}).flat()[0] : null;
        showFlash(msg || '현물 입고 목록을 불러오지 못했습니다.', true);
    } finally {
        loading.value = false;
    }
}
function loadFirstPage() { paging.page = 1; load(); }
function onPage({ page: p, perPage }) { Object.assign(paging, { page: p, perPage }); load(); }
function onSort({ key, dir }) { Object.assign(sort, { key, dir }); loadFirstPage(); }

// ---- 엑셀 ----
const exportColumns = [
    { header: '전표 번호', name: 'txn_no' },
    { header: '입고일', name: 'occurred_at' },
    { header: '구분', name: 'mode_label' },
    { header: '원래 품번', name: 'from_item_code' },
    { header: '원래 LOT', name: 'from_lot_no' },
    { header: '작업지시', name: 'wo_no' },
    { header: '원래 창고', name: 'from_warehouse' },
    { header: '현물 품번', name: 'item_code' },
    { header: '품명', name: 'item_name' },
    { header: '규격', name: 'item_spec' },
    { header: '현물 LOT', name: 'lot_no' },
    { header: '받은 창고', name: 'warehouse_name' },
    { header: '수량', name: 'qty' },
    { header: '단위', name: 'spec_unit' },
    { header: '고객사', name: 'partner_name' },
    { header: '사유', name: 'remark' },
    { header: '등록자', name: 'creator_name' },
    { header: '상태', name: 'status_label' },
];
async function exportRows() {
    const { data } = await window.axios.get(route('order.repair.stock.list'), { params: params({ export: 1 }) });
    return (data.rows ?? []).map(r => ({ ...r, from_item_code: r.from_item?.item_code ?? '', status_label: r.status === 'CANCELED' ? '취소' : '완료' }));
}

// ---- 입고 · 취소 ----
function openForm() {
    modalStore.open(RepairStockForm, {
        onSaved: (txnNo, warnings = []) => {
            const base = `${txnNo} 현물 입고되었습니다.`;
            showFlash(warnings.length ? `${base} ⚠ ${warnings.join(' / ')}` : base);
            loadFirstPage();
        },
        modalTitle: '현물 입고',
    }, { size: 'xl', closeOnClickOutside: false });
}

async function cancelChecked() {
    const target = checkedRows.value.filter(r => r.status !== 'CANCELED');
    if (!target.length) {
        showFlash('취소할 수 있는 현물 입고( 완료 )가 없습니다.', true);
        return;
    }
    const result = await showAlert('현물 입고 취소', `선택한 ${pickedTextOf(target, 'txn_no')}을 취소합니다.\n현물품 재고를 빼고, 생산완료품에서 바꾼 것이면 원래 제품 재고로 되돌립니다.\n공정 중 전환이면 멈춘 작업지시를 다시 엽니다.\n받은 현물을 이미 쓰거나 옮겼으면 취소할 수 없습니다.`, 'warning', 'confirm');
    if (!result.isConfirmed) return;
    await run(async () => {
        const { data } = await window.axios.post(route('order.repair.stock.cancel'), { stock_txn_idxs: target.map(r => r.stock_txn_idx) });
        showFlash(`${data.canceled}건을 취소했습니다.`);
    });
}
</script>
