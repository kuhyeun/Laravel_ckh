<!-- 계측기 점검 이력 ( 12-01 · 계측기 관리 — 목록 행을 누르면 ) — 모달 본체 · 설비보전관리 이력 창과 같은 모양
     - 위 : 계측기 정보( 보기 ) · 점검 기준 · 다음 점검일 · 미점검 — [정보 수정] 으로 GaugeForm ( 쓰기 권한 )
     - 아래 : 점검 이력 ( CheckHistory — 한 줄씩 [추가] · ✕ ) — 바로 저장된다 -->
<template>
    <div class="mt-3 text-sm">

        <div class="relative grid grid-cols-4 gap-x-4 gap-y-2 pl-3 pr-28 py-2.5 rounded border border-gray-200 bg-gray-50/60">
            <div v-for="f in INFO" :key="f.key" class="min-w-0">
                <p class="text-xs text-gray-500">{{ f.label }}</p>
                <p class="h-6 flex items-center truncate" :class="f.key === 'missed_date' && g.missed_date ? 'text-red-600 font-semibold' : 'text-gray-800'" :title="f.fmt ? f.fmt(g) : g[f.key]">{{ f.fmt ? f.fmt(g) : (g[f.key] || '—') }}</p>
            </div>
            <BaseButton v-if="canWrite" size="sm" variant="secondary" class="absolute top-2 right-2" @click="openEdit">정보 수정</BaseButton>
        </div>

        <CheckHistory class="mt-4" :checks="checks" :types="opts.types ?? {}" :results="opts.results ?? {}" :result-class="RESULT_CLASS"
            :can-write="canWrite" :can-add="canWrite" :errors="rowErrors" :on-add="addCheck" @remove="removeCheck" />

        <ModalFooter>
            <BaseButton variant="secondary" size="sm" @click="$emit('close')">닫기</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import CheckHistory from '@core/Components/Equip/CheckHistory.vue';
import GaugeForm from '@core/Components/Equip/GaugeForm.vue';
import { useModalStore } from '@core/Stores/modalStore';
import { useToast } from '@core/Composables/useToast';
import { showAlert } from '@core/Utils/message';
import { toastErrors } from '@core/Composables/useFormErrors';

const props = defineProps({
    gauge:    { type: Object,   required: true },   // 목록 행
    opts:     { type: Object,   default: () => ({}) },   // formData ( users · equipments · types · results )
    canWrite: { type: Boolean,  default: false },
    onChange: { type: Function, default: null },   // 정보 · 이력 바뀜 → 목록 다시 읽기
});
defineEmits(['close']);
const modalStore = useModalStore();
const { showFlash } = useToast();

const RESULT_CLASS = { PASS: 'text-green-700', FAIL: 'text-red-600', ADJUSTED: 'text-amber-700' };
const INFO = [
    { key: 'gauge_no', label: '관리번호' },
    { key: 'gauge_name', label: '계측기명' },
    { key: 'model', label: '규격 · 모델', fmt: (g) => [g.model, g.maker].filter(Boolean).join(' · ') || '—' },
    { key: 'measure_range', label: '측정 범위 · 정밀도', fmt: (g) => [g.measure_range, g.accuracy].filter(Boolean).join(' · ') || '—' },
    { key: 'check_text', label: '점검 기준' },
    { key: 'next_date', label: '다음 점검일' },
    { key: 'missed_date', label: '미점검', fmt: (g) => g.missed_date ? `${g.missed_date} 예정 점검 안 함` : (g.check_cycle && g.check_cycle !== 'NONE' ? '없음' : '—') },
    { key: 'location', label: '사용 위치 · 담당자', fmt: (g) => [g.location, g.manager_name].filter(Boolean).join(' · ') || '—' },
];

const g      = ref({ ...props.gauge });
const checks = ref([]);
const errorMsg  = ref('');
toastErrors(errorMsg);   // 오류 문구는 Toast ( 12-11 )
const rowErrors = ref({});
const failMsg = (e, fallback) => e.response?.status === 403 ? '권한이 없습니다.' : (e.response?.status === 404 ? '계측기를 찾을 수 없습니다. 목록을 새로고침하세요.' : fallback);

function apply(data) {
    g.value = data.gauge;
    checks.value = data.checks ?? [];
}
async function reload() {
    apply((await window.axios.get(route('equip.gauge.show', g.value.gauge_idx))).data);
}

// 정보 수정 — 정보 창을 위에 겹쳐 연다 · 저장하면 여기 다시 읽기
function openEdit() {
    modalStore.open(GaugeForm, {
        gauge: g.value, opts: props.opts, canWrite: props.canWrite,
        onSaved: async (saved) => { showFlash(`${saved.gauge_no} 저장했습니다.`); await reload(); props.onChange?.(); },
        modalTitle: `계측기 수정 [ ${g.value.gauge_no} ]`,
    }, { size: 'xl', closeOnClickOutside: false });
}

async function addCheck(row) {
    rowErrors.value = {}; errorMsg.value = '';
    try {
        apply((await window.axios.post(route('equip.gauge.checkAdd'), { gauge_idx: g.value.gauge_idx, ...row })).data);
        props.onChange?.();
        return true;
    } catch (e) {
        if (e.response?.status === 422) {
            rowErrors.value = e.response.data.errors || {};
            const other = Object.entries(rowErrors.value).filter(([k]) => k !== 'check_date').flatMap(([, v]) => v);
            if (other.length) errorMsg.value = other.join('\n');
        } else errorMsg.value = failMsg(e, '점검 이력을 넣지 못했습니다.');
        return false;
    }
}

async function removeCheck(c) {
    const r = await showAlert('점검 이력 지우기', `${c.check_date} · ${c.check_type_label} · ${c.result_label} 이력을 지웁니다.`, 'warning', 'confirm');
    if (!r.isConfirmed) return;
    try {
        apply((await window.axios.post(route('equip.gauge.checkDelete'), { gauge_check_idx: c.check_idx })).data);
        props.onChange?.();
    } catch (e) {
        errorMsg.value = failMsg(e, '지우지 못했습니다.');
    }
}

onMounted(async () => {
    try { await reload(); } catch (e) { errorMsg.value = failMsg(e, '계측기 정보를 불러오지 못했습니다.'); }
});
</script>
