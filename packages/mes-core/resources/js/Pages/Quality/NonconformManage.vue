<!-- 부적합품 처리 ( 12-09 · 품질관리 6012 ) — 서버 Quality/NonconformController
     - 공정 · 외주 · 출하검사 불량( 초 · 중 · 종물 제외 )을 폐기 · 새로 생산 · 재작업( 공정 불량 · 12-21 )으로 정한다 · 기본은 처리 대기만
     - 행을 누르면 처리 창( NonconformForm ) — 수량을 나눠 여러 번 처리할 수 있다 -->
<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">
        <SearchBar :model-value="search" :date-bases="[{ value: 'occurred_at', label: '발생일' }]" :fields="SEARCH_FIELDS" :loading="loading" :blank="blankFilters" @search="loadFirst">
            <BaseSelect v-model="search.state" :options="STATES" class="w-32" />
            <BaseSelect v-model="search.insp_type" :options="TYPES" class="w-32" />
        </SearchBar>

        <div class="flex-1 min-w-0 flex flex-col border border-gray-200 overflow-hidden">
            <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                <span class="text-sm font-semibold text-gray-600">부적합품 목록 · <span class="text-xs text-gray-400">{{ paging.total.toLocaleString() }} 건<template v-if="search.state === 'WAIT'"> · 처리 대기는 기간과 상관없이 모두 보입니다</template></span></span>
                <div class="flex items-center gap-1.5">
                    <GridSettingButton :grid="grid" />
                    <ExcelExportButton :grid="grid" layout="nonconform.list" :rows="exportRows" :columns="columns" filename="부적합품 처리" />
                </div>
            </div>
            <div class="flex-1 min-h-0 flex flex-col">
                <DataGrid ref="grid" :loading="loading" setting-key="list" class="flex-1" :data="rows" :columns="columns" :options="{}"
                    :pagination="paging" empty-text="조건에 맞는 부적합품이 없습니다." @row-click="openForm" @page="onPage" @sort="onSort" />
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
import ExcelExportButton from '@core/Components/Common/ExcelExportButton.vue';
import SearchBar from '@core/Components/Common/SearchBar.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import NonconformForm from '@core/Components/Quality/NonconformForm.vue';
import { useModalStore } from '@core/Stores/modalStore';
import { useToast } from '@core/Composables/useToast';
import { COLORS } from '@core/Utils/colors';
import { escapeHtml } from '@core/Utils/gridTree';
import { itemLabel, fmtNum } from '@core/Utils/format';

defineOptions({ layout: AppLayout });
const { showFlash } = useToast();
const modalStore = useModalStore();

const page   = usePage();
const myPerm = computed(() => page.props.permissions?.[page.props.menuCode] ?? {});

const INSP_LABEL = { PROCESS: '공정', SUBCON: '외주', SHIPPING: '출하' };
const SEARCH_FIELDS = [
    { value: 'item_code', label: '품번' }, { value: 'item_name', label: '품명' }, { value: 'lot_no', label: 'LOT' },
    { value: 'ref_no', label: '작업지시 · 출하번호' }, { value: 'reason', label: '불량 상세' },
];
const STATES = [{ value: 'WAIT', label: '처리 대기' }, { value: 'DONE', label: '처리 완료' }, { value: '', label: '상태 전체' }];
const TYPES  = [{ value: '', label: '구분 전체' }, { value: 'PROCESS', label: '공정 · 외주' }, { value: 'SHIPPING', label: '출하' }];
const blankFilters = () => ({ state: 'WAIT', insp_type: '' });
const search = reactive({ date_basis: 'occurred_at', from: '', to: '', keyword: '', search_field: '', ...blankFilters() });

// ---- 칸 ----
const stateOf = (r) => r.remaining <= 0 ? '처리 완료' : r.remaining < r.qty ? '일부 처리' : '처리 대기';
const doneText = (r) => [['폐기', r.scrap], ['새로 생산', r.remake], ['재작업', r.rework], ['기존', r.closed]].filter(([, q]) => q > 0).map(([n, q]) => `${n} ${fmtNum(q)}`).join(' · ');
const CLS = 'cursor-pointer';
const columns = [
    { header: '발생일시', name: 'occurred_at', width: 130, align: 'center', sortable: true, className: CLS },
    { header: '구분', name: 'insp_type', width: 60, align: 'center', className: CLS, formatter: ({ row }) => INSP_LABEL[row.insp_type] ?? '' },
    { header: '작업지시 · 출하', name: 'ref_no', width: 150, className: CLS, escapeHTML: true },
    { header: '공정', name: 'op_name', width: 90, className: CLS, escapeHTML: true },
    { header: '품목', name: 'item_code', minWidth: 180, sortable: true, className: CLS, formatter: ({ row }) => escapeHtml(itemLabel(row)) },
    { header: 'LOT', name: 'lot_no', width: 120, className: CLS, escapeHTML: true },
    { header: '불량 유형', name: 'defect_type', width: 90, align: 'center', sortable: true, className: CLS, escapeHTML: true },
    { header: '불량 상세', name: 'reason', minWidth: 100, className: CLS, escapeHTML: true },
    { header: '불량 수량', name: 'qty', width: 85, align: 'right', sortable: true, className: CLS, formatter: ({ row }) => fmtNum(row.qty) },
    { header: '남은 수량', name: 'remaining', width: 85, align: 'right', className: CLS,
      formatter: ({ row }) => row.remaining > 0 ? `<span style="color:${COLORS.red600};font-weight:600">${fmtNum(row.remaining)}</span>` : '0' },
    { header: '처리 내용', name: 'done_text', width: 150, className: CLS, formatter: ({ row }) => doneText(row) },
    { header: '상태', name: 'state', width: 80, align: 'center', className: CLS,
      formatter: ({ row }) => `<span style="color:${row.remaining > 0 ? COLORS.amber700 : COLORS.gray400};font-weight:600">${stateOf(row)}</span>` },
];

// ---- 조회 ----
const grid    = ref(null);
const rows    = ref([]);
const loading = ref(false);
const paging  = reactive({ page: 1, perPage: 50, total: 0 });
const sort    = reactive({ key: '', dir: '' });

function params(extra = {}) {
    const p = { ...search, ...extra };
    if (search.state === 'WAIT') delete p.from, delete p.to;   // 처리 대기는 오래된 것도 빠지지 않게
    if (sort.key) Object.assign(p, { sort: sort.key, dir: sort.dir });
    return Object.fromEntries(Object.entries(p).filter(([, v]) => v !== '' && v !== null && v !== undefined));
}
async function load() {
    loading.value = true;
    try {
        const { data } = await window.axios.get(route('quality.nonconform.list'), { params: params({ page: paging.page, perPage: paging.perPage }) });
        rows.value     = data.rows ?? [];
        paging.total   = data.total ?? 0;
        paging.page    = data.page ?? 1;
        paging.perPage = data.perPage ?? paging.perPage;
    } catch (e) {
        showFlash((e.response?.status === 422 && Object.values(e.response.data.errors ?? {}).flat()[0]) || '부적합품 목록을 불러오지 못했습니다.', true);
    } finally {
        loading.value = false;
    }
}
function loadFirst() { paging.page = 1; load(); }
function onPage({ page: p, perPage }) { Object.assign(paging, { page: p, perPage }); load(); }
function onSort({ key, dir }) { Object.assign(sort, { key, dir }); loadFirst(); }
async function exportRows() {
    const { data } = await window.axios.get(route('quality.nonconform.list'), { params: params({ export: 1 }) });
    return (data.rows ?? []).map(r => ({ ...r, insp_type: INSP_LABEL[r.insp_type] ?? '', item_code: itemLabel(r), done_text: doneText(r), state: stateOf(r) }));
}

function openForm(row) {
    modalStore.open(NonconformForm, {
        modalTitle: `부적합품 처리 [ ${row.ref_no ?? ''} ${itemLabel(row)} ]`,
        defectIdx: row.defect_idx,
        canWrite: myPerm.value.can_write === true,
        canDelete: myPerm.value.can_delete === true,
        onChanged: load,
    }, { size: 'xl', closeOnClickOutside: false });
}
</script>
