<!-- 현물수정관리 ( 2005 · 12-09 ) / 수주관리 > 현물수정관리 — 방식이 바뀌어 다시 만들 품목 ( 3단계 : 고객사 · 품목 직접 입력 )
     - 12-15 ( 2차 3단계 ) : 줄마다 「현물 연결」 = 상태( 미입고 / 일부 / 입고 완료 ) · 연결된 현물 / 수량 — 현물 입고 탭 [연결]로 붙는다
     - 수주관리 목록과 같은 모양( 트리 : 현물수정 → 품목 줄 · 서버 페이징 ) — 수주관리에는 나오지 않는다
     - 작업지시 · 출하는 수주와 똑같이 이어진다 ( 자재 없이 )
     - 체크 → [마감] · [다시 열기] · [삭제]( 작업지시 · 출하가 있으면 막힘 )
     - 탭 ( 12-09 · 재설계 2단계 ) : [현물수정] · [현물 입고]( RepairStockTab — 제품 재고 · 돌아온 출하품을 현물품으로 ) · 처음 열 때 불러오고 그 뒤로는 숨겨 둔다
       12-15 : 탭을 옮길 때마다 옮겨 간 탭 목록을 다시 불러온다 ( 조건 · 페이지 그대로 — 연결 상태가 조회를 눌러야 바뀌었다 ) -->
<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">
        <PageTabs :tabs="TABS" :model-value="tab" @update:model-value="openTab" />

        <RepairStockTab v-if="opened.stock" ref="stockTab" v-show="tab === 'stock'" :can-write="canWrite" />

        <div v-show="tab === 'order'" class="flex flex-col flex-1 min-h-0">
        <div class="flex items-center gap-1 pb-2 shrink-0">
            <BaseButton v-if="canWrite" size="sm" variant="primary" @click="openModal(null)">+ 등록</BaseButton>
            <BaseButton v-if="canDelete" size="sm" variant="danger" :disabled="!checkedRows.length || busy" @click="deleteChecked">삭제</BaseButton>
            <BaseButton v-if="canWrite" size="sm" variant="secondary" :disabled="!checkedRows.length || busy" @click="changeStatus('CLOSED')">마감</BaseButton>
            <BaseButton v-if="canWrite" size="sm" variant="secondary" :disabled="!checkedRows.length || busy" @click="changeStatus('CONFIRMED')">다시 열기</BaseButton>
        </div>

        <SearchBar :model-value="search" :date-bases="DATE_BASES" :fields="SEARCH_FIELDS" :loading="loading" :blank="blankFilters" @search="loadFirstPage">
            <BaseSelect v-model="search.partner_idx" :options="partnerOptions" class="w-44" />
            <BaseSelect v-model="search.status" :options="STATUS_OPTIONS" class="w-32" />
        </SearchBar>

        <div class="flex-1 min-w-0 flex flex-col border border-gray-200 overflow-hidden">
            <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                <span class="text-sm font-semibold text-gray-600">현물수정 목록 · <span class="text-xs text-gray-400">{{ paging.total.toLocaleString() }} 건</span></span>
                <div class="flex items-center gap-1.5">
                    <GridSettingButton :grid="mainGrid" />
                    <ExcelExportButton layout="repair_order.list" :rows="exportRows" :columns="exportColumns" filename="현물수정목록" />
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
                    empty-text="조건에 맞는 현물수정이 없습니다."
                    @row-click="row => openModal(row)"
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
import { ref, reactive, computed, onMounted } from 'vue';
import PageTabs from '@core/Components/Common/PageTabs.vue';
import { usePage } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import AppLayout from '@core/Layouts/AppLayout.vue';
import DataGrid from '@core/Components/Common/DataGrid.vue';
import GridSettingButton from '@core/Components/Common/GridSettingButton.vue';
import SearchBar from '@core/Components/Common/SearchBar.vue';
import ExcelExportButton from '@core/Components/Common/ExcelExportButton.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import RepairOrderForm from '@core/Components/Order/RepairOrderForm.vue';
import RepairStockTab from '@core/Components/Order/RepairStockTab.vue';
import { useModalStore } from '@core/Stores/modalStore';
import { useToast } from '@core/Composables/useToast';
import { useListAction } from '@core/Composables/useListAction';
import { showAlert } from '@core/Utils/message';
import { COLORS } from '@core/Utils/colors';
import { todayYmd } from '@core/Utils/calendar';
import { itemLabel, fmtNum } from '@core/Utils/format';
import { ditto, escapeHtml, pick, mergeSingleLine, pickedText as pickedTextOf } from '@core/Utils/gridTree';
import { ORDER_STATUSES, orderStatusLabel, orderStatusColor, progressLabel, progressColor } from '@core/Components/Order/orderCodes';

defineOptions({ layout: AppLayout });
const mainGrid   = ref(null);
const modalStore = useModalStore();
const { showFlash } = useToast();

const page      = usePage();
const myPerm    = computed(() => page.props.permissions?.[page.props.menuCode] ?? {});
const canWrite  = computed(() => myPerm.value.can_write  === true);
const canDelete = computed(() => myPerm.value.can_delete === true);

// ---- 탭 ----
const TABS   = [{ key: 'order', label: '현물수정' }, { key: 'stock', label: '현물 입고' }];
const tab    = ref('order');
const opened = reactive({ stock: false });
const stockTab = ref(null);
// 탭을 옮기면 그 탭 목록을 다시 불러온다 ( 12-15 · 검색 조건 · 페이지 그대로 ) — 다른 탭의 연결 · 입고 · 취소가 바로 보이게
//   현물 입고 탭을 처음 열 때는 탭이 스스로 불러온다
function openTab(key) {
    if (key === tab.value) return;
    tab.value = key;
    if (key === 'order') load();
    else if (opened.stock) stockTab.value?.reload();
    else opened.stock = true;
}

// ---- 검색 ----
const DATE_BASES = [
    { value: 'order_date', label: '접수일' },
    { value: 'due_date',   label: '납품일' },
];
const SEARCH_FIELDS = [
    { value: 'order_no',    label: '현물수정 번호' },
    { value: 'order_name',  label: '프로젝트명' },
    { value: 'item_code',   label: '품번' },
    { value: 'item_name',   label: '품명' },
];
// 미확정은 없다 ( 등록하면 바로 확정 )
const STATUS_OPTIONS = [{ value: '', label: '상태 전체' }, ...ORDER_STATUSES.filter(s => s.value !== 'DRAFT').map(s => ({ value: s.value, label: s.label }))];
const blankFilters = () => ({ partner_idx: '', status: '' });
const search   = reactive({ date_basis: 'order_date', from: '', to: '', keyword: '', ...blankFilters() });
const partners = ref([]);
const partnerOptions = computed(() => [{ value: '', label: '고객사 전체' }, ...partners.value.map(p => ({ value: p.partner_idx, label: p.partner_name }))]);

// ---- 그리드 ----
const gridOptions = { rowHeaders: 'checkbox', treeColumnOptions: { name: 'order_no', useIcon: false, useCascadingCheckbox: false } };
const num = (v) => (v === null || v === undefined || v === '') ? '' : fmtNum(v);
const CLS = 'cursor-pointer';
const LINK_LABEL = { NONE: ['미입고', COLORS.red600], PART: ['일부', COLORS.amber600], FULL: ['입고 완료', COLORS.blue600] };   // 현물 연결 ( 12-15 )
const columns = [
    { header: '현물수정 번호', name: 'order_no', width: 180, sortable: true, className: CLS, formatter: ({ row }) => row.is_line ? `${row.order_no} - ${row.line_no}` : row.order_no },
    { header: '접수일', name: 'order_date', width: 100, align: 'center', sortable: true, className: CLS, formatter: ditto(r => r.order_date ?? '') },
    { header: '고객사', name: 'partner_name', width: 140, sortable: true, className: CLS, formatter: ditto(r => escapeHtml(r.partner_name)) },
    { header: '프로젝트명', name: 'order_name', width: 140, className: CLS, formatter: ditto(r => escapeHtml(r.order_name)) },
    { header: '품목', name: 'item_summary', minWidth: 220, className: CLS, escapeHTML: true, formatter: pick(r => r.item_summary, r => itemLabel(r)) },
    { header: '현물 연결', name: 'linked_qty', width: 130, align: 'right', className: CLS,
      formatter: pick(() => '', r => {
          const [label, color] = LINK_LABEL[r.link_state] ?? LINK_LABEL.NONE;
          return `<span style="color:${color};font-weight:600">${label}</span> <span style="color:#6b7280">${num(r.linked_qty)} / ${num(r.qty)}</span>`;
      }) },
    { header: '수량', name: 'qty', width: 90, align: 'right', className: CLS, formatter: pick(() => '', r => escapeHtml(`${num(r.qty)} ${r.spec_unit ?? ''}`)) },
    { header: '생산', name: 'produced_qty', width: 80, align: 'right', className: CLS, formatter: pick(() => '', r => num(r.produced_qty)) },
    { header: '출하', name: 'shipped_qty', width: 80, align: 'right', className: CLS, formatter: pick(() => '', r => num(r.shipped_qty)) },
    { header: '금액', name: 'total_amount', width: 100, align: 'right', sortable: true, className: CLS, formatter: pick(r => num(r.total_amount), r => num(r.is_line ? r.amount : r.total_amount)) },
    { header: '납품일', name: 'next_due_date', width: 100, align: 'center', sortable: true, className: CLS,
      formatter: ({ row }) => {
          const line = row.is_line || row._single;
          const d    = line ? row.due_date : row.next_due_date;
          if (!d) return '';
          return row.status === 'CONFIRMED' && (!line || row.line_status === 'OPEN') && d < todayYmd() ? `<span style="color:${COLORS.red600}">${d}</span>` : d;
      } },
    { header: '사유', name: 'remark', minWidth: 140, className: CLS, escapeHTML: true },
    { header: '단계', name: 'stage', width: 90, align: 'center', className: CLS, formatter: pick(() => '', r => `<span style="color:${progressColor(r.stage)}">${progressLabel(r.stage)}</span>`) },
    { header: '상태', name: 'status', width: 80, align: 'center', className: CLS,
      formatter: ditto(r => `<span style="color:${orderStatusColor(r.status)};font-weight:600">${orderStatusLabel(r.status)}</span>`) },
];

const rows        = ref([]);
const loading     = ref(false);
const checkedRows = ref([]);
const paging      = reactive({ page: 1, perPage: 50, total: 0 });
const sort        = reactive({ key: '', dir: '' });
const { busy, run } = useListAction(load, { notFound: '현물수정을 찾을 수 없습니다.' });

// ---- 조회 ----
function params(extra = {}) {
    const p = { ...search, ...extra };
    if (sort.key) Object.assign(p, { sort: sort.key, dir: sort.dir });
    return Object.fromEntries(Object.entries(p).filter(([, v]) => v !== '' && v !== null && v !== undefined));
}
async function load() {
    loading.value = true;
    try {
        const { data } = await window.axios.get(route('order.repair.list'), { params: params({ page: paging.page, perPage: paging.perPage }) });
        rows.value        = mergeSingleLine(data.rows ?? [], { prefer: 'head', lockChildren: true });
        checkedRows.value = [];
        paging.total   = data.total ?? 0;
        paging.page    = data.page ?? 1;
        paging.perPage = data.perPage ?? paging.perPage;
    } catch (e) {
        const msg = e.response?.status === 422 ? Object.values(e.response.data.errors ?? {}).flat()[0] : null;
        showFlash(msg || '현물수정 목록을 불러오지 못했습니다.', true);
    } finally {
        loading.value = false;
    }
}
function loadFirstPage() { paging.page = 1; load(); }
function onPage({ page: p, perPage }) { Object.assign(paging, { page: p, perPage }); load(); }
function onSort({ key, dir }) { Object.assign(sort, { key, dir }); loadFirstPage(); }

// ---- 엑셀 : 줄 단위로 펼침 ----
const exportColumns = [
    { header: '현물수정 번호', name: 'order_no' },
    { header: '접수일', name: 'order_date' },
    { header: '고객사', name: 'partner_name' },
    { header: '프로젝트명', name: 'order_name' },
    { header: '품번', name: 'item_code' },
    { header: '품명', name: 'item_name' },
    { header: '규격', name: 'item_spec' },
    { header: '수량', name: 'qty' },
    { header: '단위', name: 'spec_unit' },
    { header: '현물 연결', name: 'link_label' },
    { header: '연결 수량', name: 'linked_qty' },
    { header: '생산', name: 'produced_qty' },
    { header: '출하', name: 'shipped_qty' },
    { header: '단가', name: 'unit_price' },
    { header: '금액', name: 'amount' },
    { header: '납품일', name: 'due_date' },
    { header: '사유', name: 'remark' },
    { header: '담당자', name: 'manager_name' },
    { header: '단계', name: 'stage_label' },
    { header: '상태', name: 'status_label' },
];
async function exportRows() {
    const { data } = await window.axios.get(route('order.repair.list'), { params: params({ export: 1 }) });
    return (data.rows ?? []).flatMap(o => o._children.map(l => ({ ...l, link_label: (LINK_LABEL[l.link_state] ?? LINK_LABEL.NONE)[0], stage_label: progressLabel(l.stage), status_label: orderStatusLabel(o.status) })));
}

// ---- 등록 · 수정 ----
function openModal(row) {
    modalStore.open(RepairOrderForm, {
        orderIdx: row?.sales_order_idx ?? null,
        canWrite: canWrite.value,
        onSaved: (saved, warnings = []) => {
            const base = `${saved.order_no} ${row ? '수정' : '등록'}되었습니다.`;
            showFlash(warnings.length ? `${base} ⚠ ${warnings.join(' / ')}` : base);
            load();
        },
        modalTitle: row ? `현물수정 [ ${row.order_no} ]` : '현물수정 등록',
    }, { size: 'xl', closeOnClickOutside: false });
}

// ---- 마감 · 다시 열기 · 삭제 ----
const pickedText = (list) => pickedTextOf(list, 'order_no');

async function changeStatus(to) {
    const closing = to === 'CLOSED';
    const target  = checkedRows.value.filter(r => r.status === (closing ? 'CONFIRMED' : 'CLOSED'));
    if (!target.length) {
        showFlash(closing ? '마감할 수 있는 현물수정( 확정 )이 없습니다.' : '다시 열 수 있는 현물수정( 완료 )이 없습니다.', true);
        return;
    }
    const result = await showAlert(closing ? '현물수정 마감' : '다시 열기', `선택한 ${pickedText(target)}을 ${closing ? '완료' : '확정'} 상태로 바꿉니다.`, 'question', 'confirm');
    if (!result.isConfirmed) return;
    await run(async () => {
        const { data } = await window.axios.post(route('order.repair.status'), { sales_order_idxs: target.map(r => r.sales_order_idx), status: to });
        showFlash(`${data.changed}건을 ${closing ? '완료' : '확정'} 상태로 바꿨습니다.`);
    });
}

async function deleteChecked() {
    const target = checkedRows.value;
    const result = await showAlert('현물수정 삭제', `선택한 ${pickedText(target)}을 삭제합니다.\n작업지시 · 출하 · 연결된 현물이 있으면 삭제할 수 없습니다.\n지운 현물수정과 첨부는 되돌릴 수 없습니다.`, 'warning', 'confirm');
    if (!result.isConfirmed) return;
    await run(async () => {
        const { data } = await window.axios.post(route('order.repair.del'), { sales_order_idxs: target.map(r => r.sales_order_idx) });
        const parts = [];
        if (data.deleted)  parts.push(`${data.deleted}건 삭제`);
        if (data.canceled) parts.push(`${data.canceled}건 취소( 취소된 작업지시 · 출하 기록 있음 )`);
        showFlash(parts.join(' · '));
    });
}

onMounted(async () => {
    try {
        partners.value = (await window.axios.get(route('order.repair.formData'))).data.partners ?? [];
    } catch (e) {
        partners.value = [];
    }
});
</script>
