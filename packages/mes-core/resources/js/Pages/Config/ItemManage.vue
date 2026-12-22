<!-- 품목관리 ( BAS-02 ) / 기준정보관리 > 품목관리
     - 검색 : 품번·품명 + 대분류 + 사용 여부 ( 기본 사용중 )
     - 행 클릭 → 수정 모달( ItemForm ) / [+ 등록] → 빈 모달
     - 체크박스 선택 → [삭제] = 미사용 처리( 소프트 삭제, ADR 0019 ). 물리 삭제 없음
       미사용 품목은 목록에서 회색, 수정 모달에서 다시 사용으로 되살림 -->
<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">
        <!-- 헤더 -->
        <div class="flex items-center gap-1 pb-2 shrink-0">
            <BaseButton v-if="canWrite" size="sm" variant="primary" @click="openModal(null)">+ 등록</BaseButton>
            <BaseButton v-if="canDelete" size="sm" variant="danger" :disabled="checkedCount === 0 || deleting" @click="deleteChecked">
                삭제
            </BaseButton>
            <ExcelImportButton
                v-if="canWrite"
                layout="item.import"
                validate-route="config.item.import.validate"
                commit-route="config.item.import.commit"
                :ref-lists="importRefLists"
                filename="품목_일괄등록"
                :on-done="onImported"
            />
        </div>

        <!-- 검색바 -->
        <div class="flex flex-wrap items-center gap-2 px-3 py-2 mb-3 border border-gray-200 bg-gray-50/70 shrink-0">
            <BaseSelect v-model="search.item_type" :options="typeFilterOptions" class="w-32" size="md" />
            <BaseSelect v-model="search.is_use" :options="USE_FILTER_OPTIONS" class="w-28" size="md" />
            <!-- 검색 조건 · 검색어 ( 11-30 · 구매관리와 같은 순서 — 통합검색 = 전부 · 서버 SearchesKeyword ) -->
            <BaseSelect v-model="search.search_field" :options="SEARCH_FIELD_OPTIONS" class="w-32" size="md" />
            <BaseInput v-model="search.keyword" class="w-60" placeholder="검색어를 입력하세요" @keyup.enter="loadItemsFirst" />
            <BaseButton size="sm" variant="primary" :disabled="showBusy" @click="loadItemsFirst">조회</BaseButton>
            <BaseButton size="sm" variant="secondary" @click="resetSearch">초기화</BaseButton>
        </div>

        <!-- 목록 -->
        <div class="flex-1 min-w-0 flex flex-col border border-gray-200 overflow-hidden">
            <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                <span class="text-sm font-semibold text-gray-600">품목 목록 · <span class="text-xs text-gray-400">{{ paging.total.toLocaleString() }} 건</span></span>
                <div class="flex items-center gap-2">
                    <div class="flex items-center gap-1.5">
                        <GridSettingButton :grid="mainGrid" />
                        <ExcelExportButton :grid="mainGrid" layout="item.list" :rows="exportRows" :columns="itemColumns" filename="품목목록" />
                    </div>
                </div>
            </div>
            <div class="flex-1 min-h-0">
                <DataGrid
                    ref="mainGrid"
                    :loading="loading"
                    setting-key="main"
                    class="h-full"
                    :data="items"
                    :pagination="paging"
                    :columns="itemColumns"
                    :options="gridOptions"
                    empty-text="등록된 품목이 없습니다."
                    @row-click="openModal"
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
import { usePage } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import AppLayout from '@core/Layouts/AppLayout.vue';
import DataGrid from '@core/Components/Common/DataGrid.vue';
import GridSettingButton from '@core/Components/Common/GridSettingButton.vue';
import ExcelExportButton from '@core/Components/Common/ExcelExportButton.vue';
import ExcelImportButton from '@core/Components/Common/ExcelImportButton.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import { useDelayedBusy } from '@core/Composables/useDelayedBusy';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import ItemForm from '@core/Components/Config/ItemForm.vue';
import { useModalStore } from '@core/Stores/modalStore';
import { showAlert } from '@core/Utils/message';
import { ITEM_TYPES, itemTypeLabel, itemKindLabel } from '@core/Components/Config/itemCodes';
import { COLORS } from '@core/Utils/colors';
import { useToast } from '@core/Composables/useToast';
import { itemLabel } from '@core/Utils/format';

defineOptions({ layout: AppLayout });
const mainGrid = ref(null);   // 메인 그리드 — 열 설정( 사용자별 ) · 엑셀이 그 설정을 따른다

const modalStore = useModalStore();

// 이 페이지( 품목관리 ) 권한
const page     = usePage();
const menuCode = page.props.menuCode;
const myPerm   = computed(() => page.props.permissions?.[menuCode] ?? {});
const canWrite  = computed(() => myPerm.value.can_write  === true);
const canDelete = computed(() => myPerm.value.can_delete === true);

// ---- 검색 ----
const USE_FILTER_OPTIONS = [
    { value: 'Y', label: '사용중' },
    { value: 'N', label: '미사용' },
    { value: '',  label: '전체' },
];
const typeFilterOptions = [{ value: '', label: '대분류 전체' }, ...ITEM_TYPES];

const blankSearch = () => ({ search_field: '', keyword: '', item_type: '', is_use: 'Y' });
const SEARCH_FIELD_OPTIONS = [{ value: '', label: '통합검색' }, { value: 'item_code', label: '품번' }, { value: 'item_name', label: '품명' }, { value: 'spec', label: '규격' }, { value: 'material', label: '재질' }];   // 검색 조건 ( 11-30 )
const search = reactive(blankSearch());

// ---- 그리드 ----
const gridOptions = {
    rowHeaders: 'checkbox',
};

const fmtNum = ({ value }) => (value === null || value === undefined || value === '') ? '' : Number(value).toLocaleString();

const itemColumns = [
    { header: '품번',     name: 'item_code',    minWidth: 140, className: 'cursor-pointer', sortable: true },
    { header: '품명',     name: 'item_name',    minWidth: 200, className: 'cursor-pointer', sortable: true },
    { header: '대분류',   name: 'item_type', sortable: true,    width: 90,  align: 'center', className: 'cursor-pointer', formatter: ({ value }) => itemTypeLabel(value) },
    { header: '소분류',   name: 'item_kind', sortable: true,    width: 90,  align: 'center', className: 'cursor-pointer', formatter: ({ value }) => itemKindLabel(value) },
    { header: '단위',     name: 'spec_unit', sortable: true,    width: 80,  align: 'center', className: 'cursor-pointer' },
    { header: '규격',     name: 'spec',         width: 180, className: 'cursor-pointer', sortable: true, dash: true },
    { header: '재질',     name: 'material',     width: 180, className: 'cursor-pointer', sortable: true, escapeHTML: true, dash: true },
    { header: '안전재고', name: 'safety_stock', sortable: true, width: 100, align: 'right',  className: 'cursor-pointer', formatter: fmtNum },
    { header: '판매단가', name: 'std_sale_price', sortable: true, width: 110, align: 'right', className: 'cursor-pointer', formatter: fmtNum },
    // 조달 구분 · 판매 여부 ( 11-13 ) — 발주서 = 구매만 · 수주 / 출하 = 판매만
    { header: '조달', name: 'procure_type', sortable: true, width: 70, align: 'center', className: 'cursor-pointer',
      formatter: ({ value }) => value === 'BUY' ? '구매' : value === 'SUPPLIED' ? '<span style="color:#7e22ce">사급</span>' : value === 'NONE' ? '생산' : '<span style="color:#d1d5db">-</span>' },   // NONE = 생산 ( 11-26 )
    { header: '판매', name: 'is_sale', sortable: true, width: 60, align: 'center', className: 'cursor-pointer',
      formatter: ({ value }) => value === 'Y' ? '판매' : '<span style="color:#d1d5db">-</span>' },
    // BOM · 사용처 유무 ( 12-22 · 활성 BOM 기준 — 자세한 것은 품목 상세 [BOM] · [사용처] 탭 )
    //   BOM : 제품의 활성 BOM 있음 / 없음 ( 자재는 - ) · 사용처 : 이 품목을 쓰는 활성 BOM 이 있는가 ( 대체 자재 포함 )
    { header: 'BOM', name: 'has_bom', width: 70, align: 'center', className: 'cursor-pointer',
      formatter: ({ value }) => value === 'Y' ? '있음' : value === 'N' ? `<span style="color:${COLORS.red600}">없음</span>` : `<span style="color:${COLORS.gray300}">-</span>` },
    { header: '사용처', name: 'used_in', width: 70, align: 'center', className: 'cursor-pointer',
      formatter: ({ value }) => value === 'Y' ? '있음' : `<span style="color:${COLORS.gray400}">없음</span>` },
    {
        header: '사용', name: 'is_use', sortable: true, width: 60, align: 'center', className: 'cursor-pointer',
        // 미사용은 회색 텍스트
        formatter: ({ value }) => value === 'Y' ? '사용' : `<span style="color:${COLORS.gray400}">미사용</span>`,
    },
];

const items   = ref([]);
const loading = ref(false);
const showBusy = useDelayedBusy(() => loading.value);   // 조회가 길 때만 버튼 비활성 ( 깜빡임 방지 )

// ---- 그리드 체크박스 ( DataGrid 의 select 이벤트 ) ----
const checkedRows  = ref([]);
const checkedCount = computed(() => checkedRows.value.length);
const deleting     = ref(false);

// ---- 플래시 ----
const { showFlash } = useToast();   // 화면 알림 = Toast ( style-guide §7 )

// ---- 엑셀 일괄 등록 ----
// 양식의 기본 라우팅 드롭다운 : 사용 중 라우팅 코드
const importRefLists = {
    routing: async () => {
        const { data } = await window.axios.get(route('config.item.formData'));
        return (data.routings ?? []).map(r => r.routing_code);
    },
};
function onImported(result) {
    const s = result.summary;
    showFlash(`엑셀 등록 완료 — 신규 ${s.create} · 수정 ${s.update}`);
    loadItems();
}

// ---- 서버 페이징 · 정렬 · 엑셀 ( 12-14 · 데이터가 많아지면 전부 내려받지 않게 ) ----
const paging = reactive({ page: 1, perPage: 50, total: 0 });
const sort   = reactive({ key: '', dir: '' });
function listParams(extra = {}) {
    const p = Object.fromEntries(Object.entries(search).filter(([, v]) => v !== ''));
    if (sort.key) { p.sort = sort.key; p.dir = sort.dir || 'asc'; }
    return { ...p, ...extra };
}
// 엑셀 = 지금 조건 전체 ( export=1 )
async function exportRows() {
    const { data } = await window.axios.get(route('config.item.list'), { params: listParams({ export: 1 }) });
    return data.rows ?? [];
}
function loadItemsFirst() { paging.page = 1; loadItems(); }
function onPage({ page: pg, perPage }) { paging.page = pg; paging.perPage = perPage; loadItems(); }
function onSort({ key, dir }) { sort.key = key; sort.dir = dir; loadItemsFirst(); }

// 지금 페이지 다시 ( 저장 · 삭제 뒤 ) — 조회 · 검색은 loadItemsFirst
async function loadItems() {
    loading.value = true;
    try {
        const { data } = await window.axios.get(route('config.item.list'), { params: listParams({ page: paging.page, perPage: paging.perPage }) });
        items.value     = data.rows ?? [];
        paging.total   = data.total ?? 0;
        paging.page    = data.page ?? 1;
        paging.perPage = data.perPage ?? paging.perPage;
        checkedRows.value = [];
    } catch (e) {
        showFlash('품목 목록을 불러오지 못했습니다', true);
    } finally {
        loading.value = false;
    }
}

function resetSearch() {
    Object.assign(search, blankSearch());
    sort.key = ''; sort.dir = '';
    loadItemsFirst();
}

// 모달 열기 ( item 있으면 수정, 없으면 등록 )
function openModal(item) {
    modalStore.open(
        ItemForm,
        {
            item,
            canWrite: canWrite.value,
            onSaved: (saved, warnings = []) => {
                // BOM 자동 생성 · 주 자재 관련 안내를 함께 보여준다
                const base = item ? '수정되었습니다.' : '등록되었습니다.';
                showFlash(warnings.length ? `${base} ⚠ ${warnings.join(' / ')}` : base);
                loadItems();
            },
            modalTitle: item ? `품목 ${canWrite.value ? '수정' : '상세'} [ ${itemLabel(item)} ]` : '품목 등록',
        },
        { size: 'xl' }
    );
}

// 선택 삭제 = 미사용 처리 ( 물리 삭제 아님 )
async function deleteChecked() {
    const rows = checkedRows.value;
    if (!rows.length) return;

    const active = rows.filter(r => r.is_use === 'Y');
    if (!active.length) {
        showFlash('선택한 품목은 이미 미사용입니다.', true);
        return;
    }

    const names  = active.slice(0, 3).map(r => r.item_code).join(', ');
    const more   = active.length > 3 ? ` 외 ${active.length - 3}건` : '';
    const result = await showAlert(
        '품목 삭제',
        `선택한 ${active.length}건( ${names}${more} )을 미사용 처리합니다.\n기존 데이터는 유지되며, 수정 화면에서 다시 사용으로 되살릴 수 있습니다.`,
        'warning',
        'confirm'
    );
    if (!result.isConfirmed) return;

    deleting.value = true;
    try {
        const { data } = await window.axios.post(route('config.item.del'), {
            item_idxs: active.map(r => r.item_idx),
        });
        await loadItems();
        showFlash(`${data.changed ?? active.length}건이 미사용 처리되었습니다.`);
    } catch (e) {
        const status = e.response?.status;
        if (status === 403)      showFlash('삭제 권한이 없습니다.', true);
        else if (status === 404) { showFlash('품목을 찾을 수 없습니다.', true); loadItems(); }
        else                     showFlash('삭제에 실패했습니다.', true);
    } finally {
        deleting.value = false;
    }
}

onMounted(loadItems);
</script>
