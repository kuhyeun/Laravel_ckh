<!-- 발주서관리 ( PUR-01 ) / 자재관리 > 발주서관리 — docs/screens/40-구매자재.md. 수주관리와 같은 모양
     - 검색 : 공통 검색바( CMP-02 ) — 기간( 발주일 / 입고 예정일 ) + 검색어 + 구매처 + 상태( 기본 진행 중 )
     - 목록 : 서버 페이징 · 서버 정렬. 한 행 = 발주 한 건, ▸ 로 품목 줄 펼침
     - 행 클릭( 줄 포함 ) → 수정 모달( PurchaseOrderForm ) / [+ 등록] → 빈 모달
     - 체크 → [마감] : 확정 · 미확정 → 완료 / [삭제] : 입고가 없으면 지우고, 있으면 취소
     - 체크 → [미리보기 · 인쇄] : 발주서( PurchaseOrderPreview — A4 한 건 한 부 )
     - 입고 열 : 입고 끝난 줄 수 / 전체 줄 수 ( 줄에서는 입고 수량 )
     - 엑셀 : 줄 단위로 펼쳐서 검색 조건 전체( export=1 )
     - [공구 요청] 탭 ( 11-30 ) : 공구 관리에서 올린 구매요청 ( 트리 — 요청 한 건 + 공구 ) · 기본 「발주 대기」( 요청 · 일부 발주 )
         행 클릭 · 체크 → [발주 내리기] : 남은 수량이 담긴 발주 등록 창 ( 여러 요청이면 한 장에 ) · 구매처가 섞이면 그 창에 빨갛게
         [반려] 사유를 받아 요청자에게 알림 ( 발주 전 요청만 ) · [완료 처리] 일부 발주의 나머지를 닫음 -->
<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">
        <!-- 탭 ( 11-30 ) -->
        <div class="flex items-center gap-1 border-b border-gray-200 mb-2 shrink-0">
            <button v-for="t in PAGE_TABS" :key="t.key" type="button" class="px-4 py-2 text-sm border-b-2 -mb-px"
                :class="pageTab === t.key ? 'border-blue-600 text-blue-700 font-semibold' : 'border-transparent text-gray-500 hover:text-gray-700'" @click="switchPageTab(t.key)">
                {{ t.label }}
                <span v-if="t.key === 'requests' && reqWaiting" class="ml-1 px-1.5 rounded-full bg-amber-100 text-amber-800 text-xs font-semibold">{{ reqWaiting }}</span>
            </button>
        </div>

        <!-- ===== 공구 요청 ===== -->
        <template v-if="pageTab === 'requests'">
            <div v-if="canWrite" class="flex items-center gap-1 pb-2 shrink-0">
                <BaseButton size="sm" variant="primary" :disabled="!reqChecked.length || reqBusy" @click="orderFromRequests(reqChecked)">발주 내리기</BaseButton>
                <BaseButton size="sm" variant="danger" :disabled="!reqChecked.length || reqBusy" @click="rejectRequests">반려</BaseButton>
                <BaseButton size="sm" variant="secondary" :disabled="!reqChecked.length || reqBusy" @click="closeRequests">완료 처리</BaseButton>
                <span class="text-xs text-gray-400 ml-1">행을 누르거나 체크해 [발주 내리기] — 남은 수량이 담긴 발주 창이 열립니다.</span>
            </div>
            <SearchBar :model-value="reqSearch" :date-bases="REQ_DATE_BASES" :fields="REQ_FIELDS" :loading="reqLoading" :blank="reqBlank" @search="loadReqFirst">
                <BaseSelect v-model="reqSearch.status" :options="REQ_STATUS_OPTIONS" class="w-32" />
            </SearchBar>
            <div class="flex-1 min-w-0 flex flex-col border border-gray-200 overflow-hidden">
                <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                    <span class="text-sm font-semibold text-gray-600">공구 구매요청 · <span class="text-xs text-gray-400">{{ reqPaging.total.toLocaleString() }} 건</span></span>
                    <GridSettingButton :grid="reqGrid" />
                </div>
                <div class="flex-1 min-h-0 flex flex-col">
                    <DataGrid ref="reqGrid" :loading="reqLoading" setting-key="requests" class="flex-1" :data="reqRows" :columns="reqColumns"
                        :options="reqGridOptions" :pagination="reqPaging" empty-text="조건에 맞는 구매요청이 없습니다."
                        @row-click="row => canWrite && row.orderable && orderFromRequests([row])" @select="sel => reqChecked = sel.filter(r => !r.is_line)"
                        @page="onReqPage" @sort="onReqSort" />
                </div>
            </div>
        </template>

        <template v-else>
        <!-- 헤더 -->
        <div class="flex items-center gap-1 pb-2 shrink-0">
            <BaseButton v-if="canWrite" size="sm" variant="primary" @click="openModal(null)">+ 등록</BaseButton>
            <BaseButton v-if="canDelete" size="sm" variant="danger" :disabled="!checkedRows.length || busy" @click="deleteChecked">삭제</BaseButton>
            <BaseButton v-if="canWrite" size="sm" variant="secondary" :disabled="!checkedRows.length || busy" @click="closeChecked">마감</BaseButton>
            <BaseButton size="sm" variant="secondary" :disabled="!checkedRows.length" @click="openPrint">미리보기 · 인쇄</BaseButton>
        </div>

        <!-- 검색바 ( CMP-02 ) -->
        <SearchBar
            :model-value="search"
            :date-bases="DATE_BASES"
            :fields="SEARCH_FIELDS"
            :loading="loading"
            :blank="blankFilters"
            @search="loadFirstPage"
        >
            <BaseSelect v-model="search.partner_idx" :options="partnerFilterOptions" class="w-44" />
            <BaseSelect v-model="search.status" :options="STATUS_FILTER_OPTIONS" class="w-32" />
        </SearchBar>

        <!-- 목록 -->
        <div class="flex-1 min-w-0 flex flex-col border border-gray-200 overflow-hidden">
            <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                <span class="text-sm font-semibold text-gray-600">발주 목록 · <span class="text-xs text-gray-400">{{ paging.total.toLocaleString() }} 건</span></span>
                <div class="flex items-center gap-2">
                    <div class="flex items-center gap-1.5">
                        <GridSettingButton :grid="mainGrid" />
                        <ExcelExportButton layout="purchase_order.list" :rows="exportRows" :columns="exportColumns" filename="발주목록" />
                    </div>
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
                    empty-text="조건에 맞는 발주가 없습니다."
                    @row-click="row => openModal(row)"
                    @select="sel => checkedRows = sel.filter(r => !r.is_line)"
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
import { itemLabel, fmtNum } from '@core/Utils/format';
import { ditto, escapeHtml, pick, mergeSingleLine, pickedText as pickedTextOf } from '@core/Utils/gridTree';
import GridSettingButton from '@core/Components/Common/GridSettingButton.vue';
import SearchBar from '@core/Components/Common/SearchBar.vue';
import ExcelExportButton from '@core/Components/Common/ExcelExportButton.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import PurchaseOrderPreview from '@core/Components/Purchase/PurchaseOrderPreview.vue';
import PurchaseOrderForm from '@core/Components/Purchase/PurchaseOrderForm.vue';
import { useModalStore } from '@core/Stores/modalStore';
import { showAlert } from '@core/Utils/message';
import { STATUS_FILTER_OPTIONS, orderStatusLabel, orderStatusColor, lineStatusLabel } from '@core/Components/Purchase/purchaseCodes';
import { COLORS } from '@core/Utils/colors';
import { useToast } from '@core/Composables/useToast';
import { useListAction } from '@core/Composables/useListAction';
import { todayYmd } from '@core/Utils/calendar';
import { REQUEST_STATUS_FILTER, requestStatusLabel, requestStatusColor } from '@core/Components/Purchase/purchaseCodes';

defineOptions({ layout: AppLayout });
const mainGrid = ref(null);   // 메인 그리드 — 열 설정( 사용자별 ) · 엑셀이 그 설정을 따른다

const modalStore = useModalStore();

// 이 페이지 권한
const page      = usePage();
const menuCode  = page.props.menuCode;
const myPerm    = computed(() => page.props.permissions?.[menuCode] ?? {});
const canWrite  = computed(() => myPerm.value.can_write  === true);
const canDelete = computed(() => myPerm.value.can_delete === true);

// ---- 검색 ----
const DATE_BASES = [
    { value: 'order_date', label: '발주일' },
    { value: 'due_date',   label: '입고 예정일' },
];
// 검색 조건 ( 서버 PurchaseOrderController applyKeyword 의 키 — 통합검색은 SearchBar 가 붙인다 )
const SEARCH_FIELDS = [
    { value: 'order_no',   label: '발주번호' },
    { value: 'order_name', label: '발주명' },
    { value: 'item_code',  label: '품번' },
    { value: 'item_name',  label: '품명' },
];
const blankFilters = () => ({ partner_idx: '', status: '' });
const search = reactive({ date_basis: 'order_date', from: '', to: '', keyword: '', ...blankFilters() });

const partners = ref([]);
const partnerFilterOptions = computed(() => [
    { value: '', label: '구매처 전체' },
    ...partners.value.map(p => ({ value: p.partner_idx, label: p.partner_name })),
]);

// ---- 그리드 ----
const gridOptions = {
    rowHeaders: 'checkbox',
    treeColumnOptions: { name: 'order_no', useIcon: false, useCascadingCheckbox: false },
};

const num    = (v) => (v === null || v === undefined || v === '') ? '' : fmtNum(v);
// 줄이 하나인 주문은 한 행으로 합친다 ( _single — 스타일 가이드 §5 트리 ) : 품목 · 수량 · 금액 같은 줄 값 칸은 줄 값, 머리 값 칸 · 상태는 그대로 ( Utils/gridTree )
const todayStr = todayYmd;   // 현지 날짜 ( Utils/calendar )

// 사용자가 입력한 글자가 들어가는 열은 escapeHTML ( formatter 결과도 글자 그대로 )
const columns = [
    { header: '발주번호', name: 'order_no', width: 190, sortable: true, className: 'cursor-pointer',
      formatter: ({ row }) => row.is_line ? `${row.order_no} - ${row.line_no}` : row.order_no },
    { header: '발주일', name: 'order_date', width: 100, align: 'center', sortable: true, className: 'cursor-pointer',
      formatter: ditto(r => r.order_date ?? '') },
    { header: '구매처', name: 'partner_name', width: 140, sortable: true, className: 'cursor-pointer',
      formatter: ditto(r => escapeHtml(r.partner_name)) },
    { header: '발주명', name: 'order_name', minWidth: 120, className: 'cursor-pointer',
      formatter: ditto(r => escapeHtml(r.order_name)) },
    { header: '품목', name: 'item_summary', minWidth: 160, sortable: true, className: 'cursor-pointer', escapeHTML: true,
      formatter: pick(r => r.item_summary, r => itemLabel(r)) },
    { header: '규격', name: 'item_spec', width: 110, sortable: true, className: 'cursor-pointer', escapeHTML: true },
    { header: '재질', name: 'item_material', width: 90, sortable: true, className: 'cursor-pointer', escapeHTML: true },
    // 수량 : 품목이 여럿인 발주( 부모 행 )는 비움 ( 11-30 · 수주관리 · 수주금액관리와 같이 ) · 줄 · 한 줄 발주는 그 줄 수량 + 단위
    { header: '수량', name: 'total_qty', width: 100, align: 'right', className: 'cursor-pointer',
      formatter: pick(() => '', r => `${num(r.qty)} ${r.spec_unit ?? ''}`) },
    { header: '금액', name: 'total_amount', width: 120, align: 'right', sortable: true, className: 'cursor-pointer',
      formatter: pick(r => num(r.total_amount), r => num(r.amount)) },
    { header: '입고 예정일', name: 'next_due_date', width: 100, align: 'center', sortable: true, className: 'cursor-pointer',
      // 지난 예정일( 아직 입고 전 )은 붉게
      formatter: ({ row }) => {
          const d    = row.is_line ? row.due_date : row.next_due_date;
          const open = row.is_line ? row.line_status === 'OPEN' : ['DRAFT', 'CONFIRMED'].includes(row.status);
          if (!d) return '';
          return open && d < todayStr() ? `<span style="color:${COLORS.red600}">${d}</span>` : d;
      } },
    // 입고 : 부모 = 완료 줄 / 전체 줄 · 줄 = 입고 수량 + 단위 ( 11-30 ) · 불합격도 단위
    { header: '입고', name: 'done_count', width: 110, align: 'center', className: 'cursor-pointer',
      formatter: pick(r => `${r.done_count} / ${r.line_count}`, r => `${num(r.received_qty)} ${r.spec_unit ?? ''}`.trimEnd() + (r.failed_qty ? ` <span style="color:${COLORS.red600}">( 불합격 ${num(r.failed_qty)} ${r.spec_unit ?? ''} )</span>` : '')) },
    { header: '상태', name: 'status', width: 80, align: 'center', className: 'cursor-pointer',
      formatter: ({ row }) => row.is_line
          ? `<span style="color:${COLORS.gray500}">${lineStatusLabel(row.line_status)}</span>`
          : `<span style="color:${orderStatusColor(row.status)};font-weight:600">${orderStatusLabel(row.status)}</span>` },
];

const rows        = ref([]);
const loading     = ref(false);
const { busy, run } = useListAction(load, { notFound: '발주를 찾을 수 없습니다.' });   // 마감 · 삭제 뒤 다시 읽기 · 실패 문구 ( Composables/useListAction )
const checkedRows = ref([]);
const paging      = reactive({ page: 1, perPage: 50, total: 0 });
const sort        = reactive({ key: '', dir: '' });

// ---- 플래시 ----
const { showFlash } = useToast();   // 화면 알림 = Toast ( style-guide §7 )

// ---- 조회 ----
function params(extra = {}) {
    const p = { ...search, ...extra };
    if (sort.key) Object.assign(p, { sort: sort.key, dir: sort.dir });
    return Object.fromEntries(Object.entries(p).filter(([, v]) => v !== '' && v !== null && v !== undefined));
}

// 줄은 체크 대상이 아니다 ( 머리 단위로 마감 · 삭제 )
const toGridRows = (list) => mergeSingleLine(list, { prefer: 'head', lockChildren: true });

async function load() {
    loading.value = true;
    try {
        const { data } = await window.axios.get(route('purchase.order.list'), { params: params({ page: paging.page, perPage: paging.perPage }) });
        rows.value     = toGridRows(data.rows ?? []);
        paging.total   = data.total ?? 0;
        paging.page    = data.page ?? 1;
        paging.perPage = data.perPage ?? paging.perPage;
    } catch (e) {
        const msg = e.response?.status === 422 ? Object.values(e.response.data.errors ?? {}).flat()[0] : null;
        showFlash(msg || '발주 목록을 불러오지 못했습니다.', true);
    } finally {
        loading.value = false;
    }
}

function loadFirstPage() {
    paging.page = 1;
    load();
}
function onPage({ page: p, perPage }) {
    paging.page    = p;
    paging.perPage = perPage;
    load();
}
function onSort({ key, dir }) {
    sort.key = key;
    sort.dir = dir;
    loadFirstPage();
}

// ---- 엑셀 : 줄 단위로 펼침 ----
const exportColumns = [
    { header: '발주번호', name: 'order_no' },
    { header: '발주일', name: 'order_date' },
    { header: '구매처', name: 'partner_name' },
    { header: '발주명', name: 'order_name' },
    { header: '품번', name: 'item_code' },
    { header: '품명', name: 'item_name' },
    { header: '규격', name: 'item_spec' },
    { header: '재질', name: 'item_material' },
    { header: '수량', name: 'qty' },
    { header: '단위', name: 'spec_unit' },
    { header: '단가', name: 'unit_price' },
    { header: '금액', name: 'amount' },
    { header: '입고 예정일', name: 'due_date' },
    { header: '입고 수량', name: 'received_qty' },
    { header: '상태', name: 'status_label' },
];
async function exportRows() {
    const { data } = await window.axios.get(route('purchase.order.list'), { params: params({ export: 1 }) });
    return (data.rows ?? []).flatMap(o => (o._children ?? []).map(l => ({
        ...l,
        status_label: orderStatusLabel(o.status),
    })));
}

// ---- 등록 · 수정 ----
function openModal(row) {
    const order = row ? { purchase_order_idx: row.purchase_order_idx } : null;
    modalStore.open(
        PurchaseOrderForm,
        {
            order,
            canWrite: canWrite.value,
            onSaved: (saved, warnings = [], opts = {}) => {
                if (opts.silent) { load(); return; }   // 날짜 수정 : 알림은 수정 창이 띄웠다 ( 11-25 )
                const base = row ? `${saved.order_no} 수정되었습니다.` : `${saved.order_no} 등록되었습니다.`;
                showFlash(warnings.length ? `${base} ⚠ ${warnings.join(' / ')}` : base);
                load();
            },
            modalTitle: row ? `발주 ${canWrite.value ? '수정' : '상세'} [ ${row.order_no} ]` : '발주 등록',
        },
        { size: 'xl', closeOnClickOutside: false }
    );
}

// ---- 발주서 미리보기 · 인쇄 ( 체크한 발주 ) ----
function openPrint() {
    modalStore.open(PurchaseOrderPreview, { modalTitle: '발주서', ids: checkedRows.value.map(r => r.purchase_order_idx) }, { size: 'xl' });
}

// ---- 마감 · 삭제 ----
const pickedText = (list) => pickedTextOf(list, 'order_no');

async function closeChecked() {
    const target = checkedRows.value.filter(r => ['DRAFT', 'CONFIRMED'].includes(r.status));
    if (!target.length) {
        showFlash('마감할 수 있는 발주( 미확정 · 확정 )가 없습니다.', true);
        return;
    }
    const result = await showAlert('발주 마감', `선택한 ${pickedText(target)}을 완료 처리합니다.\n수정 화면의 [다시 열기]로 되돌릴 수 있습니다.`, 'question', 'confirm');
    if (!result.isConfirmed) return;

    await run(async () => {
        const { data } = await window.axios.post(route('purchase.order.status'), {
            purchase_order_idxs: target.map(r => r.purchase_order_idx),
            status: 'CLOSED',
        });
        showFlash(`${data.changed}건을 완료 처리했습니다.`);
    });
}

async function deleteChecked() {
    const target = checkedRows.value;
    if (!target.length) return;
    const result = await showAlert(
        '발주 삭제',
        `선택한 ${pickedText(target)}을 삭제합니다.\n입고가 시작된 발주는 지우지 않고 취소 상태로 바꿉니다.\n지운 발주와 첨부는 되돌릴 수 없습니다.`,
        'warning',
        'confirm'
    );
    if (!result.isConfirmed) return;

    await run(async () => {
        const { data } = await window.axios.post(route('purchase.order.del'), {
            purchase_order_idxs: target.map(r => r.purchase_order_idx),
        });
        const parts = [];
        if (data.deleted)  parts.push(`${data.deleted}건 삭제`);
        if (data.canceled) parts.push(`${data.canceled}건 취소( 입고 있음 )`);
        showFlash(parts.join(' · ') || '처리했습니다.');
    });
}


// ===== 공구 요청 탭 ( 11-30 ) =====
const PAGE_TABS = [{ key: 'orders', label: '발주 목록' }, { key: 'requests', label: '공구 요청' }];
const pageTab   = ref('orders');
const reqWaiting = ref(0);   // 발주 대기( 요청 · 일부 발주 ) 건수
async function loadReqCount() {
    try { reqWaiting.value = (await window.axios.get(route('purchase.order.requestCount'))).data.count ?? 0; } catch (e) { /* 숫자만 */ }
}
// 탭을 바꾸면 그 탭의 검색바가 다시 그려지며 지금 조건으로 한 번 조회한다 ( SearchBar autoSearch )
function switchPageTab(key) {
    pageTab.value = key;
}

const REQ_DATE_BASES = [];   // 기간 없음 — 발주 대기는 오래된 것도 다 보여야 한다
const REQ_FIELDS = [{ value: 'request_no', label: '요청번호' }, { value: 'item', label: '공구' }, { value: 'reason', label: '사유' }];
const REQ_STATUS_OPTIONS = REQUEST_STATUS_FILTER;
const reqBlank  = () => ({ status: 'OPEN' });
const reqSearch = reactive({ date_basis: 'request_date', from: '', to: '', keyword: '', search_field: '', ...reqBlank() });
const reqGrid    = ref(null);
const reqRows    = ref([]);
const reqLoading = ref(false);
const reqChecked = ref([]);
const reqPaging  = reactive({ page: 1, perPage: 50, total: 0 });
const reqSort    = reactive({ key: '', dir: '' });
const { busy: reqBusy, run: reqRun } = useListAction(() => loadRequests(), { notFound: '구매요청을 찾을 수 없습니다.' });
const reqGridOptions = { rowHeaders: 'checkbox', treeColumnOptions: { name: 'request_no', useIcon: false, useCascadingCheckbox: false } };

const reqQty = (r, v) => `${num(v)} ${escapeHtml(r.spec_unit ?? '')}`.trimEnd();
const reqColumns = [
    { header: '요청번호', name: 'request_no', width: 170, sortable: true, className: 'cursor-pointer',
      formatter: ({ row }) => row.is_line ? `<span style="color:${COLORS.gray400}">${escapeHtml(row.request_no)}</span>` : escapeHtml(row.request_no) },
    { header: '요청일', name: 'request_date', width: 100, align: 'center', sortable: true, className: 'cursor-pointer', formatter: ditto(r => r.request_date ?? '') },
    { header: '필요일', name: 'need_date', width: 100, align: 'center', sortable: true, className: 'cursor-pointer',
      formatter: ditto(r => r.need_date ? (r.orderable && r.need_date < todayStr() ? `<span style="color:${COLORS.red600}">${r.need_date}</span>` : r.need_date) : '') },
    { header: '공구', name: 'item_summary', minWidth: 200, className: 'cursor-pointer', escapeHTML: true, formatter: pick(r => r.item_summary, r => itemLabel(r)) },
    { header: '규격', name: 'item_spec', width: 110, className: 'cursor-pointer', escapeHTML: true },
    { header: '요청 수량', name: 'qty', width: 100, align: 'right', className: 'cursor-pointer', formatter: pick(() => '', r => reqQty(r, r.qty)) },
    { header: '발주', name: 'ordered_qty', width: 90, align: 'right', className: 'cursor-pointer', formatter: pick(() => '', r => r.ordered_qty ? reqQty(r, r.ordered_qty) : '') },
    { header: '남은 수량', name: 'remain_qty', width: 90, align: 'right', className: 'cursor-pointer',
      formatter: pick(() => '', r => r.remain_qty > 0 && r.orderable ? `<span style="color:${COLORS.amber700};font-weight:600">${reqQty(r, r.remain_qty)}</span>` : '') },
    { header: '입고', name: 'received_qty', width: 90, align: 'right', className: 'cursor-pointer', formatter: pick(() => '', r => r.received_qty ? reqQty(r, r.received_qty) : '') },
    { header: '상태', name: 'status', width: 90, align: 'center', sortable: true, className: 'cursor-pointer',
      formatter: ({ row }) => row.is_line ? '' : `<span style="color:${requestStatusColor(row.status)};font-weight:600">${requestStatusLabel(row.status)}</span>` },
    { header: '요청자', name: 'requester', width: 90, align: 'center', className: 'cursor-pointer', formatter: ditto(r => escapeHtml(r.requester ?? '')) },
    { header: '사유', name: 'reason', minWidth: 140, className: 'cursor-pointer', formatter: ditto(r => escapeHtml(r.reason ?? '')) },
    { header: '발주번호', name: 'orders', width: 150, className: 'cursor-pointer', formatter: ({ row }) => row.is_line ? '' : escapeHtml((row.orders ?? []).map(o => o.order_no).join(', ')) },
    { header: '반려 · 처리', name: 'reject_reason', minWidth: 160, className: 'cursor-pointer',
      formatter: ({ row }) => row.is_line ? '' : (row.status === 'REJECTED' ? `<span style="color:${COLORS.red600}">${escapeHtml(row.reject_reason ?? '')}</span> · ${escapeHtml(row.handled_by ?? '')}` : (row.handled_by ? `${escapeHtml(row.handled_by)} · ${row.handled_at ?? ''}` : '')) },
];

function reqParams(extra = {}) {
    const p = { ...reqSearch, ...extra };
    if (reqSort.key) Object.assign(p, { sort: reqSort.key, dir: reqSort.dir });
    return Object.fromEntries(Object.entries(p).filter(([, v]) => v !== '' && v !== null && v !== undefined));
}
async function loadRequests() {
    reqLoading.value = true;
    try {
        const { data } = await window.axios.get(route('purchase.order.requests'), { params: reqParams({ page: reqPaging.page, perPage: reqPaging.perPage }) });
        reqRows.value     = mergeSingleLine(data.rows ?? [], { prefer: 'head', lockChildren: true });
        reqPaging.total   = data.total ?? 0;
        reqPaging.page    = data.page ?? 1;
        reqPaging.perPage = data.perPage ?? reqPaging.perPage;
        reqChecked.value  = [];
    } catch (e) {
        showFlash(e.response?.status === 422 ? Object.values(e.response.data.errors ?? {}).flat()[0] : '구매요청을 불러오지 못했습니다.', true);
    } finally {
        reqLoading.value = false;
    }
    loadReqCount();
}
function loadReqFirst() { reqPaging.page = 1; loadRequests(); }
function onReqPage({ page: p, perPage }) { reqPaging.page = p; reqPaging.perPage = perPage; loadRequests(); }
function onReqSort({ key, dir }) { reqSort.key = key; reqSort.dir = dir; loadReqFirst(); }

// 발주 내리기 — 고른 요청( 발주 대기만 )의 남은 수량을 담아 발주 등록 창
async function orderFromRequests(list) {
    const target = list.filter(r => r.orderable);
    if (!target.length) { showFlash('발주할 수 있는 요청( 요청 · 일부 발주 )을 고르세요.', true); return; }
    try {
        const { data } = await window.axios.get(route('purchase.order.requestLines'), { params: { purchase_request_idxs: [...new Set(target.map(r => r.purchase_request_idx))] } });
        if (!data.lines?.length) { showFlash('남은 수량이 없습니다. 목록을 새로고침하세요.', true); loadRequests(); return; }
        modalStore.open(PurchaseOrderForm, {
            order: null, preset: { lines: data.lines, suppliers: data.suppliers ?? {} }, canWrite: canWrite.value,
            onSaved: (saved, warnings = []) => {
                showFlash(`${saved.order_no} 발주했습니다.${warnings.length ? ' ⚠ ' + warnings.join(' / ') : ''}`);
                loadRequests();
            },
            modalTitle: '발주 등록 ( 구매요청 )',
        }, { size: 'xl', closeOnClickOutside: false });
    } catch (e) {
        showFlash('요청 품목을 불러오지 못했습니다.', true);
    }
}

async function rejectRequests() {
    const target = reqChecked.value.filter(r => r.status === 'REQUESTED');
    if (!target.length) { showFlash('반려할 수 있는 요청( 발주 전 「요청」 상태 )을 고르세요.', true); return; }
    const r = await showAlert('구매요청 반려', `선택한 ${pickedTextOf(target, 'request_no')}을 반려합니다.\n요청한 사람에게 알림이 갑니다.`, 'warning', 'confirm', { input: 'text', inputPlaceholder: '반려 사유 ( 필수 )', inputValidator: v => (v ?? '').trim() ? null : '반려 사유를 넣으세요.' });
    if (!r.isConfirmed) return;
    await reqRun(async () => {
        await window.axios.post(route('purchase.order.requestReject'), { purchase_request_idxs: target.map(x => x.purchase_request_idx), reason: String(r.value).trim() });
        showFlash(`${target.length}건을 반려했습니다.`);
    });
}

async function closeRequests() {
    const target = reqChecked.value.filter(r => r.status === 'PARTIAL');
    if (!target.length) { showFlash('완료 처리할 수 있는 요청( 일부 발주 )을 고르세요.', true); return; }
    const r = await showAlert('구매요청 완료 처리', `선택한 ${pickedTextOf(target, 'request_no')}의 남은 수량을 더 발주하지 않고 닫습니다.`, 'question', 'confirm');
    if (!r.isConfirmed) return;
    await reqRun(async () => {
        await window.axios.post(route('purchase.order.requestClose'), { purchase_request_idxs: target.map(x => x.purchase_request_idx) });
        showFlash(`${target.length}건을 완료 처리했습니다.`);
    });
}

// 구매처 거르기 목록 ( 첫 조회는 SearchBar 가 기본 기간을 채운 뒤 search 로 )
onMounted(async () => {
    loadReqCount();
    try {
        const { data } = await window.axios.get(route('purchase.order.formData'));
        partners.value = data.partners ?? [];
    } catch (e) {
        partners.value = [];
    }
});
</script>
