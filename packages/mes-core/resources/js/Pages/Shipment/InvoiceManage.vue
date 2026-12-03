<!-- 거래명세서 ( 7003 ) / 출하관리 > 거래명세서 — docs/screens/60-출하.md §9 · 스타일 가이드 적용
     - 11-30 : 저장된 명세서 목록 — 출하 처리 때 자동( 구분 출하 ) · [+ 명세서 발행]( 구분 직접 · 수주 품목을 가져올 수 있다 — 품목만 )
     - 행 클릭 = 고치기( InvoiceForm — 둘 다 고칠 수 있다 · 출하 명세서는 [출하 기준으로 되돌리기] ) · 체크 → [미리보기 · 인쇄] · [삭제]( 직접 발행만 )
     - 출하를 취소하면 그 명세서는 「취소」 ( 흐리게 ) · 모달의 [같은 고객사 합치기] : 인쇄만 -->
<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">
        <div class="flex items-center gap-1 pb-2 shrink-0">
            <BaseButton v-if="canWrite" variant="primary" @click="openForm(null)">+ 명세서 발행</BaseButton>
            <BaseButton variant="secondary" :disabled="!checkedRows.length" @click="openPrint(checkedRows.map(r => r.invoice_idx))">미리보기 · 인쇄</BaseButton>
            <BaseButton v-if="canDelete" variant="danger" :disabled="!checkedRows.length" @click="removeChecked">삭제</BaseButton>
        </div>

        <SearchBar
            :model-value="search"
            :date-bases="[{ value: 'trade', label: '거래일자' }]"
            :fields="SEARCH_FIELDS"
            :loading="loading"
            :blank="blankFilters"
            @search="loadFirstPage"
        >
            <PartnerSelect v-model="search.partner_idx" :options="partners" class="w-40" all-label="고객사 전체" />
            <BaseSelect v-model="search.source" :options="SOURCE_OPTIONS" class="w-28" />
            <BaseSelect v-model="search.status" :options="STATUS_OPTIONS" class="w-28" />
        </SearchBar>

        <div class="flex-1 min-w-0 flex flex-col border border-gray-200 overflow-hidden">
            <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                <span class="text-sm font-semibold text-gray-600">거래명세서 · <span class="text-xs text-gray-400">{{ paging.total.toLocaleString() }} 건 · 체크한 건마다 한 장</span></span>
                <div class="flex items-center gap-1.5">
                    <GridSettingButton :grid="mainGrid" />
                    <ExcelExportButton :rows="exportRows" :columns="columns" :grid="mainGrid" filename="거래명세서목록" />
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
                    :options="{ rowHeaders: 'checkbox' }"
                    :pagination="paging"
                    empty-text="조건에 맞는 거래명세서가 없습니다."
                    @row-click="row => openForm(row.invoice_idx)"
                    @select="sel => checkedRows = sel"
                    @page="onPage"
                    @sort="onSort"
                />
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import AppLayout from '@core/Layouts/AppLayout.vue';
import DataGrid from '@core/Components/Common/DataGrid.vue';
import ExcelExportButton from '@core/Components/Common/ExcelExportButton.vue';
import GridSettingButton from '@core/Components/Common/GridSettingButton.vue';
import SearchBar from '@core/Components/Common/SearchBar.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import InvoicePreview from '@core/Components/Shipment/InvoicePreview.vue';
import { useModalStore } from '@core/Stores/modalStore';
import { useToast, failMsg } from '@core/Composables/useToast';
import { fmtNum } from '@core/Utils/format';
import PartnerSelect from '@core/Components/Common/PartnerSelect.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import InvoiceForm from '@core/Components/Shipment/InvoiceForm.vue';
import { usePage } from '@inertiajs/vue3';
import { showAlert } from '@core/Utils/message';
import { COLORS } from '@core/Utils/colors';

defineOptions({ layout: AppLayout });
const mainGrid = ref(null);   // 메인 그리드 — 열 설정( 사용자별 ) · 엑셀이 그 설정을 따른다

const { showFlash } = useToast();   // 화면 알림 = Toast ( style-guide §7 )
const modalStore = useModalStore();

// 검색 조건 ( 서버 InvoiceController applyKeyword 의 키 — 통합검색은 SearchBar 가 붙인다 )
const SEARCH_FIELDS = [
    { value: 'invoice_no',   label: '명세서번호' },
    { value: 'partner_name', label: '고객사' },
    { value: 'item_code',    label: '품번' },
    { value: 'item_name',    label: '품명' },
    { value: 'shipment_no',  label: '출하번호' },
];
const SOURCE_OPTIONS = [{ value: '', label: '구분 전체' }, { value: 'SHIPMENT', label: '출하' }, { value: 'MANUAL', label: '직접' }];
const STATUS_OPTIONS = [{ value: '', label: '상태 전체' }, { value: 'ACTIVE', label: '정상' }, { value: 'CANCELED', label: '취소' }];
const blankFilters = () => ({ partner_idx: '', source: '', status: 'ACTIVE' });   // 거르기 기본값 — 처음 값 · [초기화] 같이 ( 스타일 가이드 §3 )
const search   = reactive({ date_basis: 'trade', from: '', to: '', keyword: '', ...blankFilters() });

const page      = usePage();
const myPerm    = computed(() => page.props.permissions?.[page.props.menuCode] ?? {});
const canWrite  = computed(() => myPerm.value.can_write === true);
const canDelete = computed(() => myPerm.value.can_delete === true);
const partners = ref([]);

const esc   = (s) => String(s ?? '').replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
const dim   = (row, html) => row.status === 'CANCELED' ? `<span style="color:${COLORS.gray400};text-decoration:line-through">${html}</span>` : html;
const money = (name, header, sortable = false) => ({ header, name, width: 110, align: 'right', sortable, className: 'cursor-pointer', formatter: ({ row, value }) => dim(row, fmtNum(value, 0)) });
const columns = [
    { header: '구분', name: 'source', width: 70, align: 'center', className: 'cursor-pointer',
      formatter: ({ value }) => value === 'SHIPMENT' ? `<span style="color:${COLORS.blue700}">출하</span>` : '직접' },
    { header: '명세서번호', name: 'invoice_no', width: 140, sortable: true, className: 'cursor-pointer', formatter: ({ row, value }) => dim(row, esc(value)) },
    { header: '거래일자', name: 'trade_date', width: 100, align: 'center', sortable: true, className: 'cursor-pointer', formatter: ({ row, value }) => dim(row, esc(value)) },
    { header: '고객사', name: 'partner_name', width: 150, className: 'cursor-pointer', formatter: ({ row, value }) => dim(row, esc(value)) },
    { header: '품목', name: 'item_label', minWidth: 200, className: 'cursor-pointer', formatter: ({ row, value }) => dim(row, esc(value)) },
    { header: '출하번호', name: 'shipment_no', width: 130, className: 'cursor-pointer', formatter: ({ value }) => esc(value ?? '') },
    money('supply', '공급가액'),
    money('tax', '세액'),
    money('total', '합계', true),
    { header: '상태', name: 'status', width: 60, align: 'center', className: 'cursor-pointer',
      formatter: ({ value }) => value === 'CANCELED' ? `<span style="color:${COLORS.red600};font-weight:600">취소</span>` : `<span style="color:${COLORS.green600}">정상</span>` },
];

const rows        = ref([]);
const loading     = ref(false);
const checkedRows = ref([]);
const paging      = reactive({ page: 1, perPage: 50, total: 0 });
const sort        = reactive({ key: '', dir: '' });

async function load() {
    loading.value = true;
    try {
        const p = { ...search, page: paging.page, perPage: paging.perPage };
        if (sort.key) Object.assign(p, { sort: sort.key, dir: sort.dir });
        const params = Object.fromEntries(Object.entries(p).filter(([, v]) => v !== '' && v !== null));
        const { data } = await window.axios.get(route('shipment.invoice.list'), { params });
        rows.value   = data.rows ?? [];
        paging.total = data.total ?? 0;
        paging.page  = data.page ?? 1;
    } catch (e) {
        showFlash(failMsg(e), true);
    } finally {
        loading.value = false;
    }
}
// 엑셀 : 지금 조건 전체 ( export=1 — 페이지와 상관없이 )
async function exportRows() {
    const p = { ...search, export: 1 };
    if (sort.key) Object.assign(p, { sort: sort.key, dir: sort.dir });
    const params = Object.fromEntries(Object.entries(p).filter(([, v]) => v !== '' && v !== null));
    const { data } = await window.axios.get(route('shipment.invoice.list'), { params });
    return data.rows ?? [];
}
function loadFirstPage() { paging.page = 1; load(); }
function onPage({ page, perPage }) { paging.page = page; paging.perPage = perPage; load(); }
function onSort({ key, dir }) { sort.key = key; sort.dir = dir; loadFirstPage(); }

// 미리보기 · 인쇄 모달
function openPrint(ids) {
    if (!ids.length) return;
    modalStore.open(InvoicePreview, { modalTitle: '거래명세서', ids }, { size: 'xl' });
}

// 발행 · 고치기 ( 11-30 )
function openForm(invoiceIdx) {
    const row = rows.value.find(r => r.invoice_idx === invoiceIdx);
    modalStore.open(InvoiceForm, {
        modalTitle: invoiceIdx ? `거래명세서 [ ${row?.invoice_no ?? ''} ]` : '거래명세서 발행',
        invoiceIdx, canWrite: canWrite.value, canDelete: canDelete.value,
        onSaved: (text) => { showFlash(text); load(); },
    }, { size: 'xl', closeOnClickOutside: false });
}

// 삭제 — 직접 발행만 ( 출하 명세서는 건너뛴다 )
async function removeChecked() {
    const list = checkedRows.value;
    const manual = list.filter(r => r.source === 'MANUAL');
    if (!manual.length) { showFlash('출하에서 만든 명세서는 지울 수 없습니다. ( 출하를 취소하면 함께 취소됩니다 )', true); return; }
    const skip = list.length - manual.length;
    const r = await showAlert('삭제', `직접 발행한 명세서 ${manual.length}건을 지웁니다.${skip ? `\n출하에서 만든 ${skip}건은 지우지 않습니다.` : ''}`, 'warning', 'confirm');
    if (!r.isConfirmed) return;
    try {
        const { data } = await window.axios.post(route('shipment.invoice.delete'), { invoice_idxs: manual.map(x => x.invoice_idx) });
        showFlash(`${data.deleted}건을 지웠습니다.`);
        load();
    } catch (e) {
        showFlash(failMsg(e), true);
    }
}

onMounted(async () => {
    try {
        const { data } = await window.axios.get(route('shipment.invoice.formData'));
        partners.value = data.partners ?? [];
    } catch (e) {
        showFlash('선택지를 불러오지 못했습니다.', true);
    }
    // 첫 조회는 검색바가 보낸다
});
</script>
