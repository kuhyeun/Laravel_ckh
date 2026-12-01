<!-- 설비보전관리 ( 9001 · 12-01 ) / 설비관리 > 설비보전관리 — 서버 Equip/EquipmentCheckController
     - 설비 등록 · 점검 기준은 기준정보관리 > 설비관리 · 여기서는 점검 이력만 쌓는다
     - 목록 : 설비 + 점검 기준 · 다음 점검일 · 미점검( 지난 예정일 이후 이력 없음 — 빨강 ) · 점검 이력 건수 · 마지막 점검 · [미점검만]
     - 행 클릭 → 이력 창( EquipmentCheckModal ) : 한 줄씩 [추가] · ✕ -->
<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">
        <div class="flex flex-wrap items-center gap-2 px-3 py-2 mb-3 border border-gray-200 bg-gray-50/70 shrink-0">
            <BaseSelect v-model="search.is_use" :options="USE_FILTER_OPTIONS" class="w-28" />
            <label class="inline-flex items-center gap-1.5 text-sm text-gray-600 cursor-pointer select-none whitespace-nowrap">
                <input type="checkbox" class="accent-blue-600" v-model="search.missed_only" true-value="1" false-value="" @change="load" /> 미점검만
            </label>
            <BaseSelect v-model="search.search_field" :options="FIELDS" class="w-32" />
            <BaseInput v-model="search.keyword" class="w-60" placeholder="검색어를 입력하세요" @keyup.enter="load" />
            <BaseButton variant="primary" :disabled="loading" @click="load">조회</BaseButton>
            <BaseButton variant="secondary" @click="reset">초기화</BaseButton>
        </div>

        <div class="flex-1 min-w-0 flex flex-col border border-gray-200 overflow-hidden">
            <div class="flex items-center justify-between px-3 py-2 bg-gray-50/70 shrink-0">
                <span class="text-sm font-semibold text-gray-600">설비 · <span class="text-xs text-gray-400">{{ rows.length }} 건</span>
                    <span v-if="missedCount" class="ml-2 px-1.5 rounded-full bg-red-50 text-red-600 text-xs font-semibold">미점검 {{ missedCount }}</span>
                </span>
                <div class="flex items-center gap-1.5">
                    <GridSettingButton :grid="grid" />
                    <ExcelExportButton :grid="grid" layout="equipment_check.list" :rows="rows" :columns="exportColumns" filename="설비보전" />
                </div>
            </div>
            <div class="flex-1 min-h-0">
                <DataGrid ref="grid" :loading="loading" setting-key="main" class="h-full" :data="rows" :columns="columns" :options="{}"
                    empty-text="설비가 없습니다. ( 기준정보관리 > 설비관리에서 등록 )" @row-click="openChecks" />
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
import EquipmentCheckModal from '@core/Components/Equip/EquipmentCheckModal.vue';
import { useModalStore } from '@core/Stores/modalStore';
import { useToast } from '@core/Composables/useToast';
import { COLORS } from '@core/Utils/colors';
import { escapeHtml } from '@core/Utils/gridTree';

defineOptions({ layout: AppLayout });
const modalStore = useModalStore();
const { showFlash } = useToast();

const page     = usePage();
const menuCode = page.props.menuCode;
const canWrite = computed(() => page.props.permissions?.[menuCode]?.can_write === true);

const USE_FILTER_OPTIONS = [{ value: 'Y', label: '사용중' }, { value: 'N', label: '미사용' }, { value: '', label: '전체' }];
const FIELDS = [{ value: '', label: '통합검색' }, { value: 'equipment_code', label: '설비코드' }, { value: 'equipment_name', label: '설비명' }];
const blank  = () => ({ is_use: 'Y', missed_only: '', search_field: '', keyword: '' });
const search = reactive(blank());

const grid    = ref(null);
const rows    = ref([]);
const loading = ref(false);
const opts    = ref({ types: {}, results: {} });
const missedCount = computed(() => rows.value.filter(r => r.overdue).length);

const RESULT_COLOR = { NORMAL: COLORS.green700, ABNORMAL: COLORS.red600, FIXED: COLORS.amber700 };
const columns = [
    { header: '설비코드', name: 'equipment_code', width: 130, sortable: true, className: 'cursor-pointer', escapeHTML: true },
    { header: '설비명', name: 'equipment_name', minWidth: 180, sortable: true, className: 'cursor-pointer', escapeHTML: true },
    { header: '라인', name: 'line_name', width: 100, align: 'center', className: 'cursor-pointer', escapeHTML: true },
    { header: '설비담당자', name: 'manager_name', width: 130, align: 'center', className: 'cursor-pointer',
      formatter: ({ row }) => escapeHtml([row.manager_name, row.sub_manager_name].filter(Boolean).join(' / ')) },
    { header: '점검 기준', name: 'check_text', width: 120, align: 'center', className: 'cursor-pointer', escapeHTML: true },
    { header: '다음 점검일', name: 'next_date', width: 110, align: 'center', sortable: true, className: 'cursor-pointer' },
    { header: '미점검', name: 'missed_date', width: 110, align: 'center', sortable: true, className: 'cursor-pointer',
      formatter: ({ value }) => value ? `<span style="color:${COLORS.red600};font-weight:600" title="이 예정일 이후 점검 이력이 없습니다">${value}</span>` : '' },
    { header: '점검 이력', name: 'check_count', width: 80, align: 'right', sortable: true, className: 'cursor-pointer',
      formatter: ({ value }) => value ? `${value}건` : `<span style="color:${COLORS.gray400}">0건</span>` },
    { header: '마지막 점검', name: 'last_date', width: 150, align: 'center', sortable: true, className: 'cursor-pointer',
      formatter: ({ row }) => row.last_date ? `${row.last_date} <span style="color:${RESULT_COLOR[row.last_result] ?? COLORS.gray500};font-weight:600">${escapeHtml(row.last_result_label)}</span>` : '' },
    { header: '사용', name: 'is_use', width: 70, align: 'center', className: 'cursor-pointer',
      formatter: ({ value }) => value === 'Y' ? '사용' : `<span style="color:${COLORS.gray400}">미사용</span>` },
];
const exportColumns = [
    { header: '설비코드', name: 'equipment_code' }, { header: '설비명', name: 'equipment_name' }, { header: '라인', name: 'line_name' },
    { header: '설비담당자( 정 )', name: 'manager_name' }, { header: '설비담당자( 부 )', name: 'sub_manager_name' }, { header: '점검 기준', name: 'check_text' },
    { header: '다음 점검일', name: 'next_date' }, { header: '미점검 예정일', name: 'missed_date' }, { header: '점검 이력', name: 'check_count' },
    { header: '마지막 점검일', name: 'last_date' }, { header: '마지막 결과', name: 'last_result_label' },
];

async function load() {
    loading.value = true;
    try {
        const params = Object.fromEntries(Object.entries(search).filter(([, v]) => v !== ''));
        rows.value = (await window.axios.get(route('equip.maintenance.list'), { params })).data.rows ?? [];
    } catch (e) {
        showFlash(e.response?.status === 422 ? Object.values(e.response.data.errors ?? {}).flat()[0] : '설비 목록을 불러오지 못했습니다.', true);
    } finally {
        loading.value = false;
    }
}
function reset() { Object.assign(search, blank()); load(); }

function openChecks(row) {
    modalStore.open(EquipmentCheckModal, {
        equipment: row, opts: opts.value, canWrite: canWrite.value, onChange: load,
        modalTitle: `설비 점검 이력 [ ${row.equipment_code} · ${row.equipment_name} ]`,
    }, { size: 'xl', closeOnClickOutside: false });
}

onMounted(async () => {
    load();
    try { opts.value = (await window.axios.get(route('equip.maintenance.formData'))).data; } catch (e) { showFlash('선택지를 불러오지 못했습니다.', true); }
});
</script>
