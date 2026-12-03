<!-- 발주서관리 ( 3002 · 12-02 ) / 자재관리 > 발주서관리 — 구매관리에서 등록한 발주를 보기만 ( 등록 · 수정 · 마감은 구매관리 )
     물품표( MaterialTag )와 같은 방식 : 목록에서 바로 발주서 미리보기 · 인쇄
     - 목록 : 발주 1건 = 1행 ( 줄은 펼치지 않는다 — 발주서 한 부 단위 ) · 서버 페이징 · 열 정렬
     - 행 클릭 = 그 발주서 / 체크 → [미리보기 · 인쇄] = 고른 발주서 모두 ( PurchaseOrderPreview — 한 건 한 부 )
     - 데이터 = 구매관리와 같은 컨트롤러( PurchaseOrderController list · sheets ) — 권한만 이 화면의 읽기 ( purchase.sheet.* ) -->
<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">
        <div class="flex items-center gap-2 pb-2 shrink-0">
            <BaseButton size="sm" variant="primary" :disabled="!checked.length" @click="openPreview(checked.map(r => r.purchase_order_idx))">미리보기 · 인쇄</BaseButton>
            <span class="text-xs text-gray-400">행을 누르면 그 발주서를 바로 미리봅니다 · 발주 등록 · 수정은 구매관리에서</span>
        </div>

        <SearchBar :model-value="search" :date-bases="DATE_BASES" :fields="SEARCH_FIELDS" :loading="loading" :blank="blankFilters" @search="loadFirstPage">
            <PartnerSelect v-model="search.partner_idx" :options="partners" all-label="구매처 전체" class="w-40" />
            <BaseSelect v-model="search.status" :options="STATUS_FILTER_OPTIONS" class="w-32" />
        </SearchBar>

        <div class="flex-1 min-w-0 min-h-0 flex flex-col border border-gray-200 overflow-hidden">
            <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                <span class="text-sm font-semibold text-gray-600">발주서 · <span class="text-xs text-gray-400">{{ paging.total.toLocaleString() }} 건{{ checked.length ? ` · ${checked.length} 건 고름` : '' }}</span></span>
                <div class="flex items-center gap-1.5">
                    <GridSettingButton :grid="grid" />
                    <ExcelExportButton :rows="exportRows" :columns="columns" :grid="grid" filename="발주서" />
                </div>
            </div>
            <div class="flex-1 min-h-0 flex flex-col">
                <DataGrid ref="grid" :loading="loading" setting-key="list" class="flex-1" :data="rows" :columns="columns" :options="{ rowHeaders: 'checkbox' }"
                    :pagination="paging" empty-text="조건에 맞는 발주가 없습니다."
                    @row-click="row => openPreview([row.purchase_order_idx])" @select="sel => checked = sel" @page="onPage" @sort="onSort" />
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
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import PurchaseOrderPreview from '@core/Components/Purchase/PurchaseOrderPreview.vue';
import { STATUS_FILTER_OPTIONS, orderStatusLabel, orderStatusColor } from '@core/Components/Purchase/purchaseCodes';
import { useModalStore } from '@core/Stores/modalStore';
import { useToast, failMsg } from '@core/Composables/useToast';
import { fmtNum } from '@core/Utils/format';
import { escapeHtml } from '@core/Utils/gridTree';
import { COLORS } from '@core/Utils/colors';
import { todayYmd } from '@core/Utils/calendar';

defineOptions({ layout: AppLayout });
const { showFlash } = useToast();
const modalStore = useModalStore();

// 검색 ( 구매관리와 같은 키 — PurchaseOrderController list )
const DATE_BASES = [{ value: 'order_date', label: '발주일' }, { value: 'due_date', label: '입고 예정일' }];
const SEARCH_FIELDS = [
    { value: 'order_no',   label: '발주번호' },
    { value: 'order_name', label: '발주명' },
    { value: 'item_code',  label: '품번' },
    { value: 'item_name',  label: '품명' },
];
const blankFilters = () => ({ partner_idx: '', status: '' });
const search = reactive({ date_basis: 'order_date', from: '', to: '', keyword: '', search_field: '', ...blankFilters() });
const grid     = ref(null);
const partners = ref([]);

const num = (v) => (v === null || v === undefined || v === '') ? '' : fmtNum(v);
const columns = [
    { header: '발주번호', name: 'order_no', width: 150, sortable: true, className: 'cursor-pointer' },
    { header: '발주일', name: 'order_date', width: 100, align: 'center', sortable: true, className: 'cursor-pointer' },
    { header: '구매처', name: 'partner_name', width: 150, sortable: true, className: 'cursor-pointer', escapeHTML: true },
    { header: '발주명', name: 'order_name', minWidth: 140, className: 'cursor-pointer', escapeHTML: true, dash: true },
    { header: '품목', name: 'item_summary', minWidth: 200, sortable: true, className: 'cursor-pointer', escapeHTML: true },
    { header: '금액', name: 'total_amount', width: 120, align: 'right', sortable: true, className: 'cursor-pointer', formatter: ({ value }) => num(value) },
    // 지난 예정일( 아직 입고 전 )은 붉게 — 구매관리와 같이
    { header: '입고 예정일', name: 'next_due_date', width: 100, align: 'center', sortable: true, className: 'cursor-pointer',
      formatter: ({ row }) => {
          const d = row.next_due_date;
          if (!d) return '';
          return ['DRAFT', 'CONFIRMED'].includes(row.status) && d < todayYmd() ? `<span style="color:${COLORS.red600}">${escapeHtml(d)}</span>` : escapeHtml(d);
      } },
    { header: '입고', name: 'done_count', width: 90, align: 'center', className: 'cursor-pointer', formatter: ({ row }) => `${row.done_count} / ${row.line_count}` },
    { header: '상태', name: 'status', width: 80, align: 'center', className: 'cursor-pointer',
      formatter: ({ value }) => `<span style="color:${orderStatusColor(value)};font-weight:600">${escapeHtml(orderStatusLabel(value))}</span>` },
];

const rows    = ref([]);
const loading = ref(false);
const checked = ref([]);
const paging  = reactive({ page: 1, perPage: 50, total: 0 });
const sort    = reactive({ key: '', dir: '' });

// 발주 1건 = 1행 ( 줄은 발주서에서 본다 )
const toRows = (list) => (list ?? []).map(({ _children, ...r }) => r);
function params(extra = {}) {
    const p = { ...search, ...extra };
    if (sort.key) Object.assign(p, { sort: sort.key, dir: sort.dir });
    return Object.fromEntries(Object.entries(p).filter(([, v]) => v !== '' && v !== null && v !== undefined));
}

async function load() {
    loading.value = true;
    try {
        const { data } = await window.axios.get(route('purchase.sheet.list'), { params: params({ page: paging.page, perPage: paging.perPage }) });
        rows.value     = toRows(data.rows);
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
// 엑셀 : 지금 조건 전체 ( export=1 )
async function exportRows() {
    const { data } = await window.axios.get(route('purchase.sheet.list'), { params: params({ export: 1 }) });
    return toRows(data.rows);
}

function openPreview(ids) {
    if (!ids.length) return;
    modalStore.open(PurchaseOrderPreview, { modalTitle: ids.length > 1 ? `발주서 ( ${ids.length} 건 )` : '발주서', ids, sheetsRoute: 'purchase.sheet.sheets' }, { size: 'xl' });
}

onMounted(async () => {
    try {
        const { data } = await window.axios.get(route('purchase.sheet.formData'));
        partners.value = data.partners ?? [];
    } catch (e) {
        showFlash('선택지를 불러오지 못했습니다.', true);
    }
    // 첫 조회는 SearchBar 가 ( autoSearch )
});
</script>
