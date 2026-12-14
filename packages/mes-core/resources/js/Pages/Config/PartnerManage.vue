<!-- 거래처관리 ( BAS-01 ) / 기준정보관리 > 거래처관리
     - 검색 : 코드·거래처명 + 구분( 구매처 / 고객사 / 외주처 ) + 사용 여부 ( 기본 사용중 )
     - 행 클릭 → 수정 모달( PartnerForm, 출고지·담당자 포함 ) / [+ 등록] → 빈 모달
     - 체크박스 선택 → [삭제] = 미사용 처리( 소프트 삭제, ADR 0019 ). 물리 삭제 없음 -->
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
                layout="partner.import"
                validate-route="config.partner.import.validate"
                commit-route="config.partner.import.commit"
                filename="거래처_일괄등록"
                :on-done="onImported"
            />
        </div>

        <!-- 검색바 -->
        <div class="flex flex-wrap items-center gap-2 px-3 py-2 mb-3 border border-gray-200 bg-gray-50/70 shrink-0">
            <BaseSelect v-model="search.role" :options="roleFilterOptions" class="w-32" size="md" />
            <BaseSelect v-model="search.is_use" :options="USE_FILTER_OPTIONS" class="w-28" size="md" />
            <!-- 검색 조건 · 검색어 ( 11-30 · 구매관리와 같은 순서 — 통합검색 = 전부 · 서버 SearchesKeyword ) -->
            <BaseSelect v-model="search.search_field" :options="SEARCH_FIELD_OPTIONS" class="w-32" size="md" />
            <BaseInput v-model="search.keyword" class="w-60" placeholder="검색어를 입력하세요" @keyup.enter="loadPartnersFirst" />
            <BaseButton size="sm" variant="primary" :disabled="showBusy" @click="loadPartnersFirst">조회</BaseButton>
            <BaseButton size="sm" variant="secondary" @click="resetSearch">초기화</BaseButton>
        </div>

        <!-- 목록 -->
        <div class="flex-1 min-w-0 flex flex-col border border-gray-200 overflow-hidden">
            <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                <span class="text-sm font-semibold text-gray-600">거래처 목록 · <span class="text-xs text-gray-400">{{ paging.total.toLocaleString() }} 건</span></span>
                <div class="flex items-center gap-2">
                    <div class="flex items-center gap-1.5">
                        <GridSettingButton :grid="mainGrid" />
                        <ExcelExportButton :grid="mainGrid" layout="partner.list" :rows="exportRows" :columns="partnerColumns" filename="거래처목록" />
                    </div>
                </div>
            </div>
            <div class="flex-1 min-h-0">
                <DataGrid
                    ref="mainGrid"
                    :loading="loading"
                    setting-key="main"
                    class="h-full"
                    :data="partners"
                    :pagination="paging"
                    :columns="partnerColumns"
                    :options="gridOptions"
                    empty-text="등록된 거래처가 없습니다."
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
import PartnerForm from '@core/Components/Config/PartnerForm.vue';
import { useModalStore } from '@core/Stores/modalStore';
import { showAlert } from '@core/Utils/message';
import { PARTNER_ROLES, partnerRoleText } from '@core/Components/Config/partnerCodes';
import { COLORS } from '@core/Utils/colors';
import { useToast } from '@core/Composables/useToast';

defineOptions({ layout: AppLayout });
const mainGrid = ref(null);   // 메인 그리드 — 열 설정( 사용자별 ) · 엑셀이 그 설정을 따른다

const modalStore = useModalStore();

// 이 페이지( 거래처관리 ) 권한
const page      = usePage();
const menuCode  = page.props.menuCode;
const myPerm    = computed(() => page.props.permissions?.[menuCode] ?? {});
const canWrite  = computed(() => myPerm.value.can_write  === true);
const canDelete = computed(() => myPerm.value.can_delete === true);

// ---- 검색 ----
const USE_FILTER_OPTIONS = [
    { value: 'Y', label: '사용중' },
    { value: 'N', label: '미사용' },
    { value: '',  label: '전체' },
];
const roleFilterOptions = [
    { value: '', label: '구분 전체' },
    ...PARTNER_ROLES.map(r => ({ value: r.role, label: r.label })),
];

const blankSearch = () => ({ search_field: '', keyword: '', role: '', is_use: 'Y' });
const SEARCH_FIELD_OPTIONS = [{ value: '', label: '통합검색' }, { value: 'partner_code', label: '거래처코드' }, { value: 'partner_name', label: '거래처명' }];   // 검색 조건 ( 11-30 )
const search = reactive(blankSearch());

// ---- 그리드 ----
const gridOptions = {
    rowHeaders: 'checkbox',
};

const partnerColumns = [
    { header: '거래처코드', name: 'partner_code', minWidth: 120, className: 'cursor-pointer', sortable: true },
    { header: '거래처명',   name: 'partner_name', minWidth: 200, className: 'cursor-pointer', sortable: true },
    { header: '구분',       name: 'roles',        minWidth: 150, align: 'center', className: 'cursor-pointer', formatter: ({ row }) => partnerRoleText(row) },
    { header: '사업자번호', name: 'biz_no', sortable: true,       width: 130, align: 'center', className: 'cursor-pointer' },
    { header: '대표자',     name: 'ceo_name', sortable: true,     width: 100, align: 'center', className: 'cursor-pointer' },
    { header: '거래처 전화번호', name: 'tel', sortable: true,     width: 130, align: 'center', className: 'cursor-pointer' },
    { header: '대표자 전화번호', name: 'ceo_tel', sortable: true, width: 130, align: 'center', className: 'cursor-pointer' },
    { header: 'FAX',        name: 'fax', sortable: true,          width: 120, align: 'center', className: 'cursor-pointer' },
    { header: '이메일',     name: 'email', sortable: true,        width: 180, className: 'cursor-pointer' },
    {
        // 입고검사 덮어쓰기 ( 없으면 업체 설정을 따름 · 입고가 없는 거래처는 빈칸 )
        header: '입고검사', name: 'incoming_inspection', width: 90, align: 'center', className: 'cursor-pointer',
        formatter: ({ row, value }) => (row.is_supplier !== 'Y' && row.is_subcon !== 'Y')
            ? ''
            : ({ NONE: '검사 안 함', FULL: '검사함' }[value] ?? `<span style="color:${COLORS.gray400}">설정에 맞춤</span>`),
    },
    { header: '담당자',     name: 'contacts_count', sortable: true, width: 70, align: 'right', className: 'cursor-pointer' },
    { header: '출고지',     name: 'sites_count', sortable: true,    width: 70, align: 'right', className: 'cursor-pointer' },
    {
        header: '사용', name: 'is_use', sortable: true, width: 70, align: 'center', className: 'cursor-pointer',
        // 미사용은 회색 텍스트
        formatter: ({ value }) => value === 'Y' ? '사용' : `<span style="color:${COLORS.gray400}">미사용</span>`,
    },
];

const partners = ref([]);
const loading  = ref(false);
const showBusy = useDelayedBusy(() => loading.value);   // 조회가 길 때만 버튼 비활성 ( 깜빡임 방지 )

// ---- 그리드 체크박스 ( DataGrid 의 select 이벤트 ) ----
const checkedRows  = ref([]);
const checkedCount = computed(() => checkedRows.value.length);
const deleting     = ref(false);

// ---- 플래시 ----
const { showFlash } = useToast();   // 화면 알림 = Toast ( style-guide §7 )

// ---- 엑셀 일괄 등록 ----
function onImported(result) {
    const sm = result.summary;
    showFlash(`엑셀 등록 완료 — 신규 ${sm.create} · 수정 ${sm.update}`);
    loadPartners();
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
    const { data } = await window.axios.get(route('config.partner.list'), { params: listParams({ export: 1 }) });
    return data.rows ?? [];
}
function loadPartnersFirst() { paging.page = 1; loadPartners(); }
function onPage({ page: pg, perPage }) { paging.page = pg; paging.perPage = perPage; loadPartners(); }
function onSort({ key, dir }) { sort.key = key; sort.dir = dir; loadPartnersFirst(); }

// 지금 페이지 다시 ( 저장 · 삭제 뒤 ) — 조회 · 검색은 loadPartnersFirst
async function loadPartners() {
    loading.value = true;
    try {
        const { data } = await window.axios.get(route('config.partner.list'), { params: listParams({ page: paging.page, perPage: paging.perPage }) });
        partners.value     = data.rows ?? [];
        paging.total   = data.total ?? 0;
        paging.page    = data.page ?? 1;
        paging.perPage = data.perPage ?? paging.perPage;
        checkedRows.value = [];
    } catch (e) {
        showFlash('거래처 목록을 불러오지 못했습니다', true);
    } finally {
        loading.value = false;
    }
}

function resetSearch() {
    Object.assign(search, blankSearch());
    sort.key = ''; sort.dir = '';
    loadPartnersFirst();
}

// 모달 열기 ( partner 있으면 수정, 없으면 등록 )
function openModal(partner) {
    modalStore.open(
        PartnerForm,
        {
            partner,
            canWrite: canWrite.value,
            onSaved: () => {
                showFlash(partner ? '수정되었습니다.' : '등록되었습니다.');
                loadPartners();
            },
            modalTitle: partner ? `거래처 ${canWrite.value ? '수정' : '상세'} [ ${partner.partner_code} ]` : '거래처 등록',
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
        showFlash('선택한 거래처는 이미 미사용입니다.', true);
        return;
    }

    const names  = active.slice(0, 3).map(r => r.partner_name || r.partner_code).join(', ');
    const more   = active.length > 3 ? ` 외 ${active.length - 3}건` : '';
    const result = await showAlert(
        '거래처 삭제',
        `선택한 ${active.length}건( ${names}${more} )을 미사용 처리합니다.\n기존 데이터는 유지되며, 수정 화면에서 다시 사용으로 되살릴 수 있습니다.`,
        'warning',
        'confirm'
    );
    if (!result.isConfirmed) return;

    deleting.value = true;
    try {
        const { data } = await window.axios.post(route('config.partner.del'), {
            partner_idxs: active.map(r => r.partner_idx),
        });
        await loadPartners();
        showFlash(`${data.changed ?? active.length}건이 미사용 처리되었습니다.`);
    } catch (e) {
        const status = e.response?.status;
        if (status === 403)      showFlash('삭제 권한이 없습니다.', true);
        else if (status === 404) { showFlash('거래처를 찾을 수 없습니다.', true); loadPartners(); }
        else                     showFlash('삭제에 실패했습니다.', true);
    } finally {
        deleting.value = false;
    }
}

onMounted(loadPartners);
</script>
