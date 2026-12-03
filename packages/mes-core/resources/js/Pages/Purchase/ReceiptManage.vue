<!-- 입고관리 ( PUR-03 ) / 자재관리 > 입고관리 — docs/screens/40-구매자재.md §11
     - 검색 : 공통 검색바 — 입고일 기간 + 검색어 + 구매처 + 상태
     - 목록 : 서버 페이징. 한 행 = 입고 한 건, ▸ 로 줄 펼침 ( 줄이 하나면 펼치지 않고 한 행 — 작업지시 · 출하와 같게 ). 기본 정렬은 등록 시각 최근 먼저 ( 방금 넣은 것이 위 — 재고-수불-설계 §4.3 )
       입고일시( 발생 )와 등록 시각을 둘 다 보여 준다 ( 소급 입력 확인 )
     - 행 클릭 → 입고 상세( 줄 상태 · 검사 · 줄 취소 ) / [+ 입고 등록] → 등록 창
     - [입고 대기] 탭 ( 12-01 ) : 확정 발주 중 덜 받은 품목 ( 구매처 상관없이 · 입고 예정일 순 · 지난 예정일 빨강 )
         행 클릭 · 체크 → [입고] : 그 구매처 · 그 품목이 담긴 등록 창 ( 구매처가 다른 품목을 함께 고르면 막음 ) -->
<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">
        <!-- 탭 ( 12-01 ) -->
        <div class="flex items-center gap-1 border-b border-gray-200 mb-2 shrink-0">
            <button v-for="t in PAGE_TABS" :key="t.key" type="button" class="px-4 py-2 text-sm border-b-2 -mb-px"
                :class="pageTab === t.key ? 'border-blue-600 text-blue-700 font-semibold' : 'border-transparent text-gray-500 hover:text-gray-700'" @click="pageTab = t.key">
                {{ t.label }}
                <span v-if="t.key === 'pending' && pendingCount" class="ml-1 px-1.5 rounded-full bg-blue-50 text-blue-700 text-xs font-semibold">{{ pendingCount }}</span>
            </button>
        </div>

        <!-- ===== 입고 대기 ===== -->
        <template v-if="pageTab === 'pending'">
            <div v-if="canWrite" class="flex items-center gap-1 pb-2 shrink-0">
                <BaseButton size="sm" variant="primary" :disabled="!pendChecked.length" @click="receiveLines(pendChecked)">입고</BaseButton>
                <span class="text-xs text-gray-400 ml-1">행을 누르거나 체크해 [입고] — 그 품목이 담긴 입고 등록 창이 열립니다. ( 같은 구매처끼리 )</span>
            </div>
            <SearchBar :model-value="pend" :fields="PEND_FIELDS" :loading="pendLoading" :blank="pendBlank" @search="loadPending">
                <BaseSelect v-model="pend.partner_idx" :options="partnerFilterOptions" class="w-44" />
                <BaseSelect v-model="pend.item_type" :options="ITEM_TYPE_OPTIONS" class="w-28" />
                <label class="inline-flex items-center gap-1.5 text-sm text-gray-600 cursor-pointer select-none whitespace-nowrap">
                    <input type="checkbox" class="accent-blue-600" v-model="pend.late_only" true-value="1" false-value="" /> 예정일 지난 것만
                </label>
            </SearchBar>
            <div class="flex-1 min-w-0 flex flex-col border border-gray-200 overflow-hidden">
                <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                    <span class="text-sm font-semibold text-gray-600">입고 대기 · <span class="text-xs text-gray-400">{{ pendRows.length.toLocaleString() }} 건</span></span>
                    <div class="flex items-center gap-1.5">
                        <GridSettingButton :grid="pendGrid" />
                        <ExcelExportButton :rows="() => pendRows" :columns="pendColumns" :grid="pendGrid" filename="입고대기" />
                    </div>
                </div>
                <div class="flex-1 min-h-0 flex flex-col">
                    <DataGrid ref="pendGrid" :loading="pendLoading" setting-key="pending" class="flex-1" :data="pendRows" :columns="pendColumns"
                        :options="canWrite ? { rowHeaders: 'checkbox' } : {}" empty-text="입고를 기다리는 발주 품목이 없습니다."
                        @row-click="row => canWrite && receiveLines([row])" @select="sel => pendChecked = sel" />
                </div>
            </div>
        </template>

        <template v-else>
            <div class="flex items-center gap-1 pb-2 shrink-0">
                <BaseButton v-if="canWrite" size="sm" variant="primary" @click="openForm">+ 입고 등록</BaseButton>
            </div>

            <SearchBar
                :model-value="search"
                :date-bases="[{ value: 'occurred_at', label: '입고일' }]"
                :fields="SEARCH_FIELDS"
                :loading="loading"
                :blank="blankFilters"
                @search="loadFirstPage"
            >
                <BaseSelect v-model="search.partner_idx" :options="partnerFilterOptions" class="w-44" />
                <BaseSelect v-model="search.status" :options="STATUS_OPTIONS" class="w-32" />
            </SearchBar>

            <div class="flex-1 min-w-0 flex flex-col border border-gray-200 overflow-hidden">
                <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                    <span class="text-sm font-semibold text-gray-600">입고 목록 · <span class="text-xs text-gray-400">{{ paging.total.toLocaleString() }} 건</span></span>
                    <div class="flex items-center gap-1.5">
                        <GridSettingButton :grid="mainGrid" />
                        <ExcelExportButton :rows="exportRows" :columns="columns" :grid="mainGrid" filename="입고목록" />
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
                        empty-text="조건에 맞는 입고가 없습니다."
                        @row-click="row => openDetail(row)"
                        @page="onPage"
                        @sort="onSort"
                    />
                </div>
            </div>
        </template>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import AppLayout from '@core/Layouts/AppLayout.vue';
import DataGrid from '@core/Components/Common/DataGrid.vue';
import { itemLabel } from '@core/Utils/format';
import { ditto, escapeHtml, fillHead, lineLike, pick, mergeSingleLine } from '@core/Utils/gridTree';
import ExcelExportButton from '@core/Components/Common/ExcelExportButton.vue';
import GridSettingButton from '@core/Components/Common/GridSettingButton.vue';
import SearchBar from '@core/Components/Common/SearchBar.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import ReceiptForm from '@core/Components/Purchase/ReceiptForm.vue';
import ReceiptDetail from '@core/Components/Purchase/ReceiptDetail.vue';
import { useModalStore } from '@core/Stores/modalStore';
import { RECEIPT_STATUSES, receiptStatusLabel, receiptStatusColor, inspModeLabel } from '@core/Components/Stock/stockCodes';
import { COLORS } from '@core/Utils/colors';
import { useToast } from '@core/Composables/useToast';

defineOptions({ layout: AppLayout });
const mainGrid = ref(null);   // 메인 그리드 — 열 설정( 사용자별 ) · 엑셀이 그 설정을 따른다

const modalStore = useModalStore();
const page     = usePage();
const menuCode = page.props.menuCode;
const canWrite = computed(() => page.props.permissions?.[menuCode]?.can_write === true);

const STATUS_OPTIONS = [{ value: '', label: '상태 전체' }, ...RECEIPT_STATUSES.map(s => ({ value: s.value, label: s.label }))];
// 검색 조건 ( 서버 ReceiptController applyKeyword 의 키 — 통합검색은 SearchBar 가 붙인다 )
const SEARCH_FIELDS = [
    { value: 'txn_no',          label: '입고번호' },
    { value: 'po_no',           label: '발주번호' },
    { value: 'item_code',       label: '품번' },
    { value: 'item_name',       label: '품명' },
    { value: 'lot_no',          label: 'LOT' },
    { value: 'external_lot_no', label: '공급처 LOT' },
    { value: 'heat_no',         label: 'Heat No' },
];
const blankFilters = () => ({ partner_idx: '', status: '' });   // 거르기 기본값 — 처음 값 · [초기화] 같이 ( 스타일 가이드 §3 )
const search = reactive({ date_basis: 'occurred_at', from: '', to: '', keyword: '', ...blankFilters() });

const partners = ref([]);
const partnerFilterOptions = computed(() => [{ value: '', label: '구매처 전체' }, ...partners.value.map(p => ({ value: p.partner_idx, label: p.partner_name }))]);

const gridOptions = { treeColumnOptions: { name: 'txn_no', useIcon: false, useCascadingCheckbox: false } };

// 줄이 하나인 입고는 한 행으로 합친다 ( 머리 + 그 줄 — _single ) : 줄 값 칸은 줄 값으로, 머리 값 칸은 그대로
const toGridRows = (list) => mergeSingleLine(list, { prefer: 'line' });   // Utils/gridTree
const num  = (v) => Number(v ?? 0).toLocaleString(undefined, { maximumFractionDigits: 6 });
const failText = (v) => v === null || v === undefined ? '-' : (v > 0 ? `<span style="color:${COLORS.red600}">${num(v)}</span>` : '0');
const blank = () => '';
const withUnit = (text, r) => text === '' || text === '-' ? text : `${text} ${escapeHtml(r.spec_unit ?? '')}`.trimEnd();   // 줄 수량 + 단위 ( 11-30 )
// 줄 행에서 머리 값을 그대로 물려받는 열 ( 화면 〃 · 엑셀 실제 값 — 스타일 가이드 §5 트리 )
const HEAD_FIELDS = ['occurred_at', 'recorded_at', 'partner_name'];

const columns = [
    { header: '입고번호', name: 'txn_no', width: 180, sortable: true, className: 'cursor-pointer', formatter: ({ row }) => row.is_line ? `${row.txn_no} - ${row.line_no}` : row.txn_no },
    { header: '입고일시', name: 'occurred_at', width: 125, align: 'center', sortable: true, className: 'cursor-pointer', formatter: ditto(r => r.occurred_at) },
    { header: '구매처', name: 'partner_name', width: 160, sortable: true, className: 'cursor-pointer', formatter: ditto(r => escapeHtml(r.partner_name)) },
    { header: '발주', name: 'po_summary', width: 140, className: 'cursor-pointer', escapeHTML: true, formatter: pick(r => r.po_summary, r => r.order_no ?? '( 직접 )') },
    // 다른 품목 입고 줄( 12-02 )은 앞에 [다른 품목] — 마우스를 올리면 발주 품목 ( 색을 입혀 escapeHTML 대신 직접 이스케이프 )
    { header: '품목', name: 'item_summary', minWidth: 180, sortable: true, className: 'cursor-pointer',
      formatter: pick(r => escapeHtml(r.item_summary), r => (r.other_of ? `<span style="color:${COLORS.amber700};font-weight:600" title="발주 품목 : ${escapeHtml(r.other_of)}">[다른 품목]</span> ` : '') + escapeHtml(itemLabel(r))) },
    { header: '규격', name: 'item_spec', width: 110, sortable: true, className: 'cursor-pointer', escapeHTML: true },
    { header: '재질', name: 'item_material', width: 90, sortable: true, className: 'cursor-pointer', escapeHTML: true },
    { header: 'LOT', name: 'lot_no', minWidth: 150, className: 'cursor-pointer', escapeHTML: true, formatter: pick(blank, r => r.lot_no ?? '') },
    { header: '상태', name: 'status', width: 110, align: 'center', className: 'cursor-pointer',
      formatter: ({ row }) => {
          const s = lineLike(row) ? row.line_status : row.status;
          const t = !lineLike(row) && s === 'WAIT' ? `검사대기 ${row.wait_count} / ${row.line_count}` : receiptStatusLabel(s);
          return `<span style="color:${receiptStatusColor(s)};font-weight:${row.is_line ? 400 : 600}">${t}</span>`;
        } },
    // 발주 · 불량 · 입고 — 입고 = 재고에 잡힌 수량( 합격분 · 무검사면 전부 ). 검사대기는 입고 칸에 회색으로 ( 아직 재고 아님 )
    //   품목이 여럿인 입고( 부모 행 )는 세 칸 모두 비움 ( 11-30 · 수주 · 구매 목록과 같이 — 품목마다 단위가 달라 합이 의미 없다 )
    //   줄 수량에는 단위 ( 11-30 · 수주 · 구매 목록과 같이 「10 EA」 )
    { header: '발주 수량', name: 'po_qty_total', width: 100, align: 'right', className: 'cursor-pointer',
      formatter: pick(() => '', r => r.po_qty === null ? `<span style="color:${COLORS.gray400}">( 직접 )</span>` : withUnit(num(r.po_qty), r)) },
    { header: '불량 수량', name: 'fail_total', width: 100, align: 'right', className: 'cursor-pointer',
    formatter: pick(() => '', r => r.line_status === 'DONE' ? withUnit(failText(r.fail_qty), r) : '') },
    { header: '입고 수량', name: 'pass_total', width: 120, align: 'right', className: 'cursor-pointer',
    formatter: pick(
          () => '',
          r => r.line_status === 'WAIT' ? `<span style="color:${COLORS.gray400}">검사대기 ${withUnit(num(r.qty), r)}</span>`
              : r.line_status === 'CANCELED' ? `<span style="color:${COLORS.gray400}">-</span>`
              : withUnit(num(r.pass_qty), r)) },
    { header: '검사', name: 'insp_mode', width: 70, align: 'center', className: 'cursor-pointer', formatter: pick(blank, r => inspModeLabel(r.insp_mode)) },
    { header: '등록', name: 'recorded_at', width: 125, align: 'center', sortable: true, className: 'cursor-pointer',
        formatter: ditto(r => `<span style="color:${COLORS.gray400}">${r.recorded_at}</span>`) },
];

const rows    = ref([]);
const loading = ref(false);
const paging  = reactive({ page: 1, perPage: 50, total: 0 });
const sort    = reactive({ key: '', dir: '' });

const { showFlash } = useToast();   // 화면 알림 = Toast ( style-guide §7 )

async function load() {
    loading.value = true;
    try {
        const p = { ...search, page: paging.page, perPage: paging.perPage };
        if (sort.key) Object.assign(p, { sort: sort.key, dir: sort.dir });
        const params = Object.fromEntries(Object.entries(p).filter(([, v]) => v !== '' && v !== null));
        const { data } = await window.axios.get(route('purchase.receipt.list'), { params });
        rows.value   = toGridRows(data.rows);
        paging.total = data.total ?? 0;
        paging.page  = data.page ?? 1;
    } catch (e) {
        showFlash('입고 목록을 불러오지 못했습니다.', true);
    } finally {
        loading.value = false;
    }
}
// 엑셀 : 지금 조건 전체 ( export=1 — 페이지와 상관없이 )
async function exportRows() {
    const p = { ...search, export: 1 };
    if (sort.key) Object.assign(p, { sort: sort.key, dir: sort.dir });
    const params = Object.fromEntries(Object.entries(p).filter(([, v]) => v !== '' && v !== null));
    const { data } = await window.axios.get(route('purchase.receipt.list'), { params });
    return fillHead(toGridRows(data.rows), HEAD_FIELDS);   // 트리 : 머리 + 줄 ( 줄에 머리 값을 채운다 · 줄이 하나면 한 행 )
}
function loadFirstPage() { paging.page = 1; load(); }
function onPage({ page: p, perPage }) { paging.page = p; paging.perPage = perPage; load(); }
function onSort({ key, dir }) { sort.key = key; sort.dir = dir; loadFirstPage(); }

function openForm() {
    modalStore.open(
        ReceiptForm,
        {
            onSaved: (rc, warnings = []) => {
                const base = rc.status === 'WAIT' ? `${rc.txn_no} 입고 등록 — 검사대기 품목이 있습니다.` : `${rc.txn_no} 입고되었습니다.`;
                showFlash(warnings.length ? `${base} ⚠ ${warnings.join(' / ')}` : base);
                loadFirstPage();
            },
            modalTitle: '입고 등록',
        },
        { size: 'xl', closeOnClickOutside: false }
    );
}

function openDetail(row) {
    modalStore.open(
        ReceiptDetail,
        { txnIdx: row.stock_txn_idx, canWrite: canWrite.value, onChange: load, modalTitle: `입고 [ ${row.txn_no} ]` },
        { size: 'xl' }
    );
}

// ===== 입고 대기 ( 12-01 ) =====
const PAGE_TABS = [{ key: 'list', label: '입고 목록' }, { key: 'pending', label: '입고 대기' }];
const pageTab = ref('list');
const pendingCount = ref(0);
async function loadPendingCount() {
    try { pendingCount.value = (await window.axios.get(route('purchase.receipt.pendingCount'))).data.count ?? 0; } catch (e) { /* 숫자만 */ }
}
const PEND_FIELDS = [{ value: 'po_no', label: '발주번호' }, { value: 'item_code', label: '품번' }, { value: 'item_name', label: '품명' }];
const ITEM_TYPE_OPTIONS = [{ value: '', label: '전체' }, { value: 'MATERIAL', label: '자재' }, { value: 'PRODUCT', label: '제품' }, { value: 'TOOL', label: '공구' }];
const TYPE_BADGE = { MATERIAL: ['자재', COLORS.gray500], PRODUCT: ['제품', COLORS.blue700], TOOL: ['공구', COLORS.amber700] };
const pendBlank = () => ({ partner_idx: '', item_type: '', late_only: '' });
// 기간 칸 없음 — 오래된 미입고도 다 보여야 한다 ( 「예정일 지난 것만」으로 거른다 )
const pend = reactive({ keyword: '', search_field: '', ...pendBlank() });
const pendGrid    = ref(null);
const pendRows    = ref([]);
const pendLoading = ref(false);
const pendChecked = ref([]);
const todayStr = () => new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10);
const pendColumns = [
    { header: '발주번호', name: 'order_no', width: 160, sortable: true, className: 'cursor-pointer', formatter: ({ row }) => `${escapeHtml(row.order_no)} - ${row.line_no}` },
    { header: '발주일', name: 'order_date', width: 100, align: 'center', sortable: true, className: 'cursor-pointer' },
    { header: '구매처', name: 'partner_name', width: 150, sortable: true, className: 'cursor-pointer', escapeHTML: true },
    { header: '구분', name: 'item_type', width: 60, align: 'center', className: 'cursor-pointer',
      formatter: ({ value }) => TYPE_BADGE[value] ? `<span style="color:${TYPE_BADGE[value][1]}">${TYPE_BADGE[value][0]}</span>` : '' },
    { header: '품목', name: 'item_code', minWidth: 200, sortable: true, className: 'cursor-pointer', formatter: ({ row }) => escapeHtml(itemLabel(row)) },
    { header: '규격', name: 'item_spec', width: 110, className: 'cursor-pointer', escapeHTML: true },
    { header: '발주 수량', name: 'qty', width: 100, align: 'right', className: 'cursor-pointer', formatter: ({ row }) => withUnit(num(row.qty), row) },
    { header: '입고', name: 'received_qty', width: 90, align: 'right', className: 'cursor-pointer',
      formatter: ({ row }) => (row.received_qty ? withUnit(num(row.received_qty), row) : '') + (row.waiting_qty ? ` <span style="color:${COLORS.gray400}">( 검사대기 ${num(row.waiting_qty)} )</span>` : '') },
    { header: '남은 수량', name: 'remaining', width: 100, align: 'right', sortable: true, className: 'cursor-pointer',
      formatter: ({ row }) => `<span style="font-weight:600">${withUnit(num(row.remaining), row)}</span>` },
    { header: '입고 예정일', name: 'due_date', width: 110, align: 'center', sortable: true, className: 'cursor-pointer',
      formatter: ({ value }) => value && value < todayStr() ? `<span style="color:${COLORS.red600};font-weight:600">${value}</span>` : (value ?? '') },
];
async function loadPending() {
    pendLoading.value = true;
    try {
        const params = Object.fromEntries(Object.entries(pend).filter(([, v]) => v !== '' && v !== null));
        const { data } = await window.axios.get(route('purchase.receipt.pending'), { params });
        pendRows.value = data.rows ?? [];
        pendChecked.value = [];
    } catch (e) {
        showFlash(e.response?.status === 422 ? Object.values(e.response.data.errors ?? {}).flat()[0] : '입고 대기 목록을 불러오지 못했습니다.', true);
    } finally {
        pendLoading.value = false;
    }
    loadPendingCount();
}
// 고른 발주 품목으로 입고 등록 창 — 구매처가 하나여야 한다 ( 입고 한 건 = 구매처 하나 )
function receiveLines(list) {
    if (!list.length) return;
    const partnersOf = [...new Set(list.map(r => r.partner_idx))];
    if (partnersOf.length > 1) { showFlash('구매처가 다른 품목은 함께 입고할 수 없습니다. 구매처별로 골라 주세요.', true); return; }
    modalStore.open(ReceiptForm, {
        poPreset: { partner_idx: partnersOf[0], line_idxs: list.map(r => r.purchase_order_line_idx) },
        onSaved: (rc, warnings = []) => {
            const base = rc.status === 'WAIT' ? `${rc.txn_no} 입고 등록 — 검사대기 품목이 있습니다.` : `${rc.txn_no} 입고되었습니다.`;
            showFlash(warnings.length ? `${base} ⚠ ${warnings.join(' / ')}` : base);
            loadPending();
        },
        modalTitle: '입고 등록',
    }, { size: 'xl', closeOnClickOutside: false });
}

onMounted(async () => {
    loadPendingCount();
    try {
        const { data } = await window.axios.get(route('purchase.receipt.formData'));
        partners.value = data.partners ?? [];
    } catch (e) {
        partners.value = [];
    }
});
</script>
