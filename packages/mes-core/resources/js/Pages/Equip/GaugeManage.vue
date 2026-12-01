<!-- 계측기 관리 ( 9002 · 12-01 ) / 설비관리 > 계측기 관리 — 서버 Equip/GaugeController
     - 목록 : 계측기 정보 + 점검 기준( 설비관리와 같은 방식 ) · 다음 점검일 · 미점검( 지난 예정일 이후 이력 없음 — 빨강 ) · 점검 이력 건수 · 마지막 점검 · [미점검만]
     - [+ 등록] → 정보 창( GaugeForm — 정보만 ) / 행 클릭 → 점검 이력 창( GaugeCheckModal — 정보 보기 · [정보 수정] · 이력 한 줄씩 추가 · ✕ )
     - 체크 → [삭제] = 미사용 ( 이력은 남김 ) -->
<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">
        <div class="flex items-center gap-1 pb-2 shrink-0">
            <BaseButton v-if="canWrite" size="sm" variant="primary" @click="openNew">+ 등록</BaseButton>
            <BaseButton v-if="canDelete" size="sm" variant="danger" :disabled="!checked.length || busy" @click="deleteChecked">삭제</BaseButton>
        </div>

        <div class="flex flex-wrap items-center gap-2 px-3 py-2 mb-3 border border-gray-200 bg-gray-50/70 shrink-0">
            <BaseSelect v-model="search.is_use" :options="USE_FILTER_OPTIONS" class="w-28" />
            <label class="inline-flex items-center gap-1.5 text-sm text-gray-600 cursor-pointer select-none whitespace-nowrap">
                <input type="checkbox" class="accent-blue-600" v-model="search.overdue_only" true-value="1" false-value="" @change="load" /> 미점검만
            </label>
            <BaseSelect v-model="search.search_field" :options="FIELDS" class="w-32" />
            <BaseInput v-model="search.keyword" class="w-60" placeholder="검색어를 입력하세요" @keyup.enter="load" />
            <BaseButton variant="primary" :disabled="loading" @click="load">조회</BaseButton>
            <BaseButton variant="secondary" @click="reset">초기화</BaseButton>
        </div>

        <div class="flex-1 min-w-0 flex flex-col border border-gray-200 overflow-hidden">
            <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                <span class="text-sm font-semibold text-gray-600">계측기 목록 · <span class="text-xs text-gray-400">{{ rows.length }} 건</span>
                    <span v-if="overdueCount" class="ml-2 px-1.5 rounded-full bg-red-50 text-red-600 text-xs font-semibold">미점검 {{ overdueCount }}</span>
                </span>
                <div class="flex items-center gap-1.5">
                    <GridSettingButton :grid="grid" />
                    <ExcelExportButton :grid="grid" layout="gauge.list" :rows="exportRows" :columns="exportColumns" filename="계측기목록" />
                </div>
            </div>
            <div class="flex-1 min-h-0">
                <DataGrid ref="grid" :loading="loading" setting-key="main" class="h-full" :data="rows" :columns="columns"
                    :options="{ rowHeaders: 'checkbox' }" empty-text="등록된 계측기가 없습니다." @row-click="openChecks" @select="sel => checked = sel" />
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
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import GaugeForm from '@core/Components/Equip/GaugeForm.vue';
import GaugeCheckModal from '@core/Components/Equip/GaugeCheckModal.vue';
import { useModalStore } from '@core/Stores/modalStore';
import { useToast } from '@core/Composables/useToast';
import { showAlert } from '@core/Utils/message';
import { COLORS } from '@core/Utils/colors';
import { escapeHtml } from '@core/Utils/gridTree';

defineOptions({ layout: AppLayout });
const modalStore = useModalStore();
const { showFlash } = useToast();

const page      = usePage();
const menuCode  = page.props.menuCode;
const myPerm    = computed(() => page.props.permissions?.[menuCode] ?? {});
const canWrite  = computed(() => myPerm.value.can_write  === true);
const canDelete = computed(() => myPerm.value.can_delete === true);

const USE_FILTER_OPTIONS = [{ value: 'Y', label: '사용중' }, { value: 'N', label: '미사용' }, { value: '', label: '전체' }];
const FIELDS = [{ value: '', label: '통합검색' }, { value: 'gauge_no', label: '관리번호' }, { value: 'gauge_name', label: '계측기명' },
    { value: 'model', label: '규격 · 모델' }, { value: 'serial_no', label: '시리얼번호' }, { value: 'location', label: '사용 위치' }];
const blank  = () => ({ is_use: 'Y', overdue_only: '', search_field: '', keyword: '' });
const search = reactive(blank());

const grid     = ref(null);
const rows     = ref([]);
const loading  = ref(false);
const busy     = ref(false);
const checked  = ref([]);
const opts     = ref({ users: [], equipments: [], types: {}, results: {} });
const overdueCount = computed(() => rows.value.filter(r => r.overdue).length);

const RESULT_COLOR = { PASS: COLORS.green700, FAIL: COLORS.red600, ADJUSTED: COLORS.amber700 };
const columns = [
    { header: '관리번호', name: 'gauge_no', width: 120, sortable: true, className: 'cursor-pointer', escapeHTML: true },
    { header: '계측기명', name: 'gauge_name', minWidth: 180, sortable: true, className: 'cursor-pointer', escapeHTML: true },
    { header: '규격 · 모델', name: 'model', width: 130, sortable: true, className: 'cursor-pointer', escapeHTML: true },
    { header: '제조사', name: 'maker', width: 110, sortable: true, className: 'cursor-pointer', escapeHTML: true },
    { header: '측정 범위', name: 'measure_range', width: 110, className: 'cursor-pointer', escapeHTML: true },
    { header: '사용 위치', name: 'location', width: 110, sortable: true, className: 'cursor-pointer', escapeHTML: true },
    { header: '담당자', name: 'manager_name', width: 90, align: 'center', className: 'cursor-pointer', escapeHTML: true },
    { header: '점검 기준', name: 'check_text', width: 120, align: 'center', className: 'cursor-pointer', escapeHTML: true },
    { header: '점검 이력', name: 'check_count', width: 80, align: 'right', sortable: true, className: 'cursor-pointer',
      formatter: ({ value }) => value ? `${value}건` : `<span style="color:${COLORS.gray400}">0건</span>` },
    { header: '마지막 점검', name: 'last_date', width: 150, align: 'center', sortable: true, className: 'cursor-pointer',
      formatter: ({ row }) => row.last_date ? `${row.last_date} <span style="color:${RESULT_COLOR[row.last_result] ?? COLORS.gray500};font-weight:600">${escapeHtml(row.last_result_label)}</span>` : '' },
    { header: '다음 점검일', name: 'next_date', width: 110, align: 'center', sortable: true, className: 'cursor-pointer' },
    { header: '미점검', name: 'missed_date', width: 110, align: 'center', sortable: true, className: 'cursor-pointer',
      formatter: ({ value }) => value ? `<span style="color:${COLORS.red600};font-weight:600" title="이 예정일 이후 점검 이력이 없습니다">${value}</span>` : '' },
    { header: '사용', name: 'is_use', width: 70, align: 'center', className: 'cursor-pointer',
      formatter: ({ value }) => value === 'Y' ? '사용' : `<span style="color:${COLORS.gray400}">미사용</span>` },
];
const exportColumns = [
    { header: '관리번호', name: 'gauge_no' }, { header: '계측기명', name: 'gauge_name' }, { header: '규격 · 모델', name: 'model' }, { header: '제조사', name: 'maker' },
    { header: '시리얼번호', name: 'serial_no' }, { header: '측정 범위', name: 'measure_range' }, { header: '정밀도', name: 'accuracy' }, { header: '사용 위치', name: 'location' },
    { header: '사용 설비', name: 'equipment_name' }, { header: '담당자', name: 'manager_name' }, { header: '구입일', name: 'purchase_date' },
    { header: '점검 기준', name: 'check_text' }, { header: '점검 이력', name: 'check_count' }, { header: '마지막 점검일', name: 'last_date' },
    { header: '마지막 결과', name: 'last_result_label' }, { header: '다음 점검일', name: 'next_date' }, { header: '미점검 예정일', name: 'missed_date' }, { header: '사용', name: 'is_use_label' }, { header: '비고', name: 'remark' },
];
const exportRows = () => rows.value.map(r => ({ ...r, is_use_label: r.is_use === 'Y' ? '사용' : '미사용' }));

async function load() {
    loading.value = true;
    try {
        const params = Object.fromEntries(Object.entries(search).filter(([, v]) => v !== ''));
        const { data } = await window.axios.get(route('equip.gauge.list'), { params });
        rows.value = data.rows ?? [];
        checked.value = [];
    } catch (e) {
        showFlash(e.response?.status === 422 ? Object.values(e.response.data.errors ?? {}).flat()[0] : '계측기 목록을 불러오지 못했습니다.', true);
    } finally {
        loading.value = false;
    }
}
function reset() { Object.assign(search, blank()); load(); }

// 등록 — 정보만 · 등록하면 바로 그 계측기의 점검 이력 창을 연다
function openNew() {
    modalStore.open(GaugeForm, {
        gauge: null, opts: opts.value, canWrite: canWrite.value,
        onSaved: async (saved) => {
            showFlash(`${saved.gauge_no} 등록했습니다.`);
            await load();
            const row = rows.value.find(r => r.gauge_idx === saved.gauge_idx);
            if (row) openChecks(row);
        },
        modalTitle: '계측기 등록',
    }, { size: 'xl', closeOnClickOutside: false });
}

// 행 클릭 — 점검 이력 창 ( 정보 수정은 그 창의 [정보 수정] )
function openChecks(row) {
    modalStore.open(GaugeCheckModal, {
        gauge: row, opts: opts.value, canWrite: canWrite.value, onChange: load,
        modalTitle: `계측기 점검 이력 [ ${row.gauge_no} · ${row.gauge_name} ]`,
    }, { size: 'xl', closeOnClickOutside: false });
}

async function deleteChecked() {
    const active = checked.value.filter(r => r.is_use === 'Y');
    if (!active.length) { showFlash('선택한 계측기는 이미 미사용입니다.', true); return; }
    const names = active.slice(0, 3).map(r => r.gauge_name).join(', ') + (active.length > 3 ? ` 외 ${active.length - 3}건` : '');
    const r = await showAlert('계측기 삭제', `선택한 ${active.length}건( ${names} )을 미사용 처리합니다.\n점검 이력은 그대로 남습니다.`, 'warning', 'confirm');
    if (!r.isConfirmed) return;
    busy.value = true;
    try {
        const { data } = await window.axios.post(route('equip.gauge.del'), { gauge_idxs: active.map(x => x.gauge_idx) });
        showFlash(`${data.changed}건이 미사용 처리되었습니다.`);
        load();
    } catch (e) {
        showFlash(e.response?.status === 403 ? '삭제 권한이 없습니다.' : '삭제에 실패했습니다.', true);
    } finally {
        busy.value = false;
    }
}

onMounted(async () => {
    load();
    try { opts.value = (await window.axios.get(route('equip.gauge.formData'))).data; } catch (e) { showFlash('선택지를 불러오지 못했습니다.', true); }
});
</script>
