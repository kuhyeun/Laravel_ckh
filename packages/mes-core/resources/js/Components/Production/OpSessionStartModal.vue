<!-- 작업 시작 ( 12-01 · 시스템 설정 production.op_run_start_stop ) — 모달 본체
     - 설비( 이 공정 설비 먼저 ) · 작업자( 기본 = 나 ) · 시작 시각( 기본 = 지금 ) → 진행 중 작업이 생긴다 ( 재고 · 실적은 아직 아무것도 )
     - 같은 작업자 · 같은 설비로 이미 진행 중이면 막는다 ( 화면 = [작업 시작] 흐림 + 안내 · 서버도 막음 · 설비 · 작업자가 다르면 여러 개 동시에 ) -->
<template>
    <div class="mt-3 text-sm">
        <div v-if="errorMsg" class="mb-3 text-xs text-red-500 whitespace-pre-line">{{ errorMsg }}</div>
        <div class="grid grid-cols-2 gap-x-4 gap-y-3">
            <FormField label="설비" :error="errors.equipment_idx">
                <BaseSelect v-model="form.equipment_idx" :options="equipOptions" class="w-full" />
            </FormField>
            <FormField label="작업자" required :error="errors.operator_idx">
                <UserSelect v-model="form.operator_idx" :users="ctx.users ?? []" placeholder="작업자 선택" class="w-full" />
            </FormField>
            <FormField label="시작 시각" class="col-span-2" :error="errors.started_at">
                <BaseDatePicker v-model="form.started_at" mode="datetime" class="w-full" />
            </FormField>
        </div>
        <p v-if="dup" class="mt-3 text-xs text-red-500">같은 설비 · 같은 작업자로 이미 진행 중인 작업이 있습니다. 설비나 작업자를 바꾸세요.</p>
        <ModalFooter>
            <BaseButton variant="secondary" size="sm" @click="$emit('close')">취소</BaseButton>
            <BaseButton variant="primary" size="sm" :disabled="saving || dup" @click="save">작업 시작</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive, computed, watch } from 'vue';
import { route } from 'ziggy-js';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import FormField from '@core/Components/Common/FormField.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import UserSelect from '@core/Components/Common/UserSelect.vue';
import { useFormErrors } from '@core/Composables/useFormErrors';
import { crewDefault, crewWorkerFor } from '@core/Components/Production/opCrew';

const props = defineProps({
    op:     { type: Object, required: true },               // 고른 공정 ( equipments · equipment_idx · sessions )
    ctx:    { type: Object, default: () => ({}) },          // formData { users, equipments, me }
    onDone: { type: Function, default: null },
});
const emit = defineEmits(['close']);

const pad = (n) => String(n).padStart(2, '0');
const nowLocal = () => { const d = new Date(); return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`; };
// 설비 · 작업자 = 작업지시에서 정한 묶음 — 이미 진행 중인 묶음은 건너뛴다 ( opCrew · 12-02 )
const form = reactive({ ...crewDefault(props.op, props.ctx.me, { skip: props.op.sessions ?? [] }), started_at: nowLocal() });
// 설비를 바꾸면 : 지금 작업자가 그 설비 묶음에 없으면 그 묶음의 첫 작업자로
watch(() => form.equipment_idx, (v) => { const w = crewWorkerFor(props.op, v, form.operator_idx); if (w !== null) form.operator_idx = w; });

// 설비 : 이 공정 설비 먼저 · 나머지는 「다른 공정」 ( 실적 등록 창과 같다 )
const equipOptions = computed(() => {
    const cand = props.op.equipments ?? [];
    const ids  = new Set(cand.map(e => Number(e.equipment_idx)));
    return [{ value: '', label: '( 설비 없음 )' },
        ...cand.map(e => ({ value: e.equipment_idx, label: e.equipment_name })),
        ...(props.ctx.equipments ?? []).filter(e => !ids.has(Number(e.equipment_idx))).map(e => ({ value: e.equipment_idx, label: cand.length ? `${e.equipment_name} ( 다른 공정 )` : e.equipment_name }))];
});
// 같은 설비 · 같은 작업자로 이미 진행 중이면 시작 막음 ( 서버도 막는다 · 설비 없음끼리도 같은 것으로 )
const norm = (v) => (v === '' || v === null || v === undefined) ? null : Number(v);
const dup = computed(() => (props.op.sessions ?? []).some(s => norm(s.equipment_idx) === norm(form.equipment_idx) && norm(s.operator_idx) === norm(form.operator_idx)));

const { errors, errorMsg, clear, handle } = useFormErrors(['equipment_idx', 'operator_idx', 'started_at']);
const saving = ref(false);
async function save() {
    saving.value = true; clear();
    try {
        await window.axios.post(route('production.opResult.session.start'), {
            work_order_op_idx: props.op.work_order_op_idx,
            equipment_idx: form.equipment_idx === '' ? null : Number(form.equipment_idx),
            operator_idx: form.operator_idx === '' ? null : Number(form.operator_idx),
            started_at: form.started_at || null,
        });
        props.onDone?.();
        emit('close');
    } catch (e) {
        handle(e, '작업을 시작하지 못했습니다.');
    } finally {
        saving.value = false;
    }
}
</script>
