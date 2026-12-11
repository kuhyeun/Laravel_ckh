<!-- 설비 점검 이력 ( 12-01 · 설비보전관리 ) — 모달 본체
     - 위 : 설비 정보( 보기만 — 등록 · 점검 기준은 기준정보관리 > 설비관리 ) · 점검 기준 · 다음 점검일 · 미점검
     - 아래 : 점검 이력 ( CheckHistory — 한 줄씩 [추가] · ✕ ) — 바로 저장된다 -->
<template>
    <div class="mt-3 text-sm">

        <div class="grid grid-cols-4 gap-x-4 gap-y-2 px-3 py-2.5 rounded border border-gray-200 bg-gray-50/60">
            <div v-for="f in INFO" :key="f.key">
                <p class="text-xs text-gray-500">{{ f.label }}</p>
                <p class="h-6 flex items-center truncate" :class="f.key === 'missed_date' && eq.missed_date ? 'text-red-600 font-semibold' : 'text-gray-800'">{{ f.fmt ? f.fmt(eq) : (eq[f.key] || '—') }}</p>
            </div>
        </div>
        <p class="mt-1 text-[11px] text-gray-400">설비 정보 · 점검 기준은 기준정보관리 > 설비관리에서 고칩니다.</p>

        <CheckHistory class="mt-4" :checks="checks" :types="opts.types ?? {}" :results="opts.results ?? {}" :result-class="RESULT_CLASS"
            :can-write="canWrite" :can-add="canWrite" :errors="rowErrors" checker-label="점검자 · 업체" checker-placeholder="예: 홍길동 / OO정비"
            :on-add="addCheck" @remove="removeCheck" />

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
import { showAlert } from '@core/Utils/message';
import { toastErrors } from '@core/Composables/useFormErrors';

const props = defineProps({
    equipment: { type: Object,   required: true },   // 목록 행
    opts:      { type: Object,   default: () => ({}) },   // formData ( types · results )
    canWrite:  { type: Boolean,  default: false },
    onChange:  { type: Function, default: null },   // 이력 바뀜 → 목록 다시 읽기
});
defineEmits(['close']);

const RESULT_CLASS = { NORMAL: 'text-green-700', ABNORMAL: 'text-red-600', FIXED: 'text-amber-700' };
const INFO = [
    { key: 'equipment_code', label: '설비코드' },
    { key: 'equipment_name', label: '설비명' },
    { key: 'line_name', label: '라인' },
    { key: 'manager_name', label: '설비담당자', fmt: (e) => [e.manager_name, e.sub_manager_name].filter(Boolean).join(' / ') || '—' },
    { key: 'check_text', label: '점검 기준' },
    { key: 'next_date', label: '다음 점검일' },
    { key: 'missed_date', label: '미점검', fmt: (e) => e.missed_date ? `${e.missed_date} 예정 점검 안 함` : (e.check_cycle && e.check_cycle !== 'NONE' ? '없음' : '—') },
    { key: 'last_date', label: '마지막 점검', fmt: (e) => e.last_date ? `${e.last_date} · ${e.last_result_label ?? ''}` : '—' },
];

const eq     = ref({ ...props.equipment });
const checks = ref([]);
const errorMsg  = ref('');
toastErrors(errorMsg);   // 오류 문구는 Toast ( 12-11 )
const rowErrors = ref({});
const failMsg = (e, fallback) => e.response?.status === 403 ? '권한이 없습니다.' : (e.response?.status === 404 ? '찾을 수 없습니다. 목록을 새로고침하세요.' : fallback);

function apply(data) {
    eq.value = data.equipment;
    checks.value = data.checks ?? [];
}

async function addCheck(row) {
    rowErrors.value = {}; errorMsg.value = '';
    try {
        const { data } = await window.axios.post(route('equip.maintenance.checkAdd'), { equipment_idx: eq.value.equipment_idx, ...row });
        apply(data);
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
        const { data } = await window.axios.post(route('equip.maintenance.checkDelete'), { equipment_check_idx: c.check_idx });
        apply(data);
        props.onChange?.();
    } catch (e) {
        errorMsg.value = failMsg(e, '지우지 못했습니다.');
    }
}

onMounted(async () => {
    try { apply((await window.axios.get(route('equip.maintenance.show', props.equipment.equipment_idx))).data); }
    catch (e) { errorMsg.value = failMsg(e, '설비 정보를 불러오지 못했습니다.'); }
});
</script>
