<!-- 설비 등록/수정 폼 ( BAS-07 ) — 모달 본체
     - equipment prop 있으면 수정, 없으면 등록
     - 등록만 한다 ( 보전·유휴는 Phase 3 ). 물림 손실은 공정관리에서 공정 × 설비로 입력
     - 관리 항목 ( 11-19 ) : 설비담당자( 정 · 부 — 사용자관리의 사용자 ) · 구매일자 · 구매비용 · 점검 기준( 미지정 · 주간 · 월간 · 연간 ) · 점검 기준날짜
       점검 기준날짜는 점검 기준에 따라 : 미지정 = 막힘 / 주간 = 요일 / 월간 = 1 ~ 31일 / 연간 = 날짜 — 점검 기준을 바꾸면 비운다
       다음 점검일 미리 보기 : 월간에서 그 달에 없는 날( 29 ~ 31일 )은 그 달의 말일 ( 서버 Equipment::nextCheckDate 와 같은 규칙 )
     - 삭제 없음 : 사용 여부로 내림 -->
<template>
    <div class="mt-3 text-sm">

        <div class="grid grid-cols-2 gap-x-4 gap-y-3">
            <!-- 새 설비는 비우면 자동( EQ-001 … · 12-03 ) · 수정은 필수 -->
            <FormField label="설비코드" :required="isEdit" :hint="isEdit ? '' : '비우면 자동'" :error="errors.equipment_code">
                <BaseInput v-model="form.equipment_code" class="w-full" :placeholder="isEdit ? '예: EQ-003' : '비우면 자동 ( 예: EQ-007 )'" :disabled="!canWrite" />
            </FormField>
            <FormField label="설비명" required :error="errors.equipment_name">
                <BaseInput v-model="form.equipment_name" class="w-full" :disabled="!canWrite" />
            </FormField>
            <!-- 라인 · PLC 코드 ( 11-25 · MES_1125 #3 ) — 지금은 저장만 · PLC 코드는 관리자만 -->
            <FormField label="라인" hint="코드관리 EQUIPMENT_LINE" :error="errors.line_code">
                <BaseSelect v-model="form.line_code" :options="lineOptions" class="w-full" :disabled="!canWrite" />
                <p v-if="!lineLoading && lineOptions.length <= 1" class="text-[11px] text-amber-600 mt-0.5">등록된 라인이 없습니다. 코드관리의 EQUIPMENT_LINE 그룹에 먼저 추가하세요.</p>
            </FormField>
            <FormField v-if="isAdmin" label="PLC 코드" hint="관리자 · 모니터링 연동용" :error="errors.plc_code">
                <BaseInput v-model="form.plc_code" class="w-full" maxlength="50" placeholder="예: PLC-01-D100" :disabled="!canWrite" />
            </FormField>
            <!-- 관리 항목 ( 11-19 ) -->
            <FormField label="설비담당자 ( 정 )" :error="errors.manager_idx">
                <BaseSelect v-model="form.manager_idx" :options="userOptions" class="w-full" :disabled="!canWrite" />
            </FormField>
            <FormField label="설비담당자 ( 부 )" :error="errors.sub_manager_idx">
                <BaseSelect v-model="form.sub_manager_idx" :options="subUserOptions" class="w-full" :disabled="!canWrite" />
            </FormField>
            <FormField label="구매일자" :error="errors.purchase_date">
                <BaseDatePicker v-model="form.purchase_date" class="w-full" :disabled="!canWrite" />
            </FormField>
            <div>
                <label class="block text-[13px] text-black font-medium mb-1">구매비용 <span class="text-xs text-gray-400">( 원 )</span></label>
                <BaseInput v-model="form.purchase_cost" type="number" min="0" class="w-full text-right" placeholder="0" :disabled="!canWrite" />
                <FieldError :error="errors.purchase_cost" />
                <p v-if="Number(form.purchase_cost) > 0" class="text-[11px] text-gray-400 mt-0.5 text-right">₩ {{ Number(form.purchase_cost).toLocaleString() }}</p>
            </div>
            <!-- 점검 ( 11-19 · 12-01 공용 CheckCycleField — 계측기 관리와 같이 ) -->
            <CheckCycleField v-model:cycle="form.check_cycle" v-model:base="form.check_base" :disabled="!canWrite" :errors="{ cycle: errors.check_cycle, base: errors.check_base }" class="col-span-2" />
            <!-- 사용 여부 : 점검 상자 아래 ( 11-19 ) -->
            <div class="col-span-2 pt-1">
                <BaseCheckbox variant="switch" v-model="form.is_use" true-value="Y" false-value="N" :disabled="!canWrite">
                    {{ form.is_use === 'Y' ? '사용' : '미사용' }}
                </BaseCheckbox>
                <p v-if="isEdit && form.is_use === 'N' && processCount > 0" class="text-xs text-amber-600 mt-1">
                    이 설비를 쓰는 공정이 {{ processCount }}개 있습니다. 미사용이어도 기존 공정에는 남고, 새로 고를 수는 없습니다.
                </p>
            </div>
            <FormField label="비고" class="col-span-2">
                <textarea v-model="form.remark" rows="2" class="base-input w-full" :class="!canWrite ? 'resize-none': 'resize-y'" :disabled="!canWrite"></textarea>
            </FormField>
        </div>

        <ModalFooter>
            <BaseButton variant="secondary" size="sm" @click="$emit('close')">{{ canWrite ? '취소' : '닫기' }}</BaseButton>
            <BaseButton v-if="canWrite" variant="primary" size="sm" :disabled="saving" @click="save">
                {{ isEdit ? '저장' : '등록' }}
            </BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive, computed } from 'vue';
import { route } from 'ziggy-js';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseCheckbox from '@core/Components/Base/BaseCheckbox.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import FormField from '@core/Components/Common/FormField.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import CheckCycleField from '@core/Components/Common/CheckCycleField.vue';
import { usePage } from '@inertiajs/vue3';
import { useCommonCode } from '@core/Composables/useCommonCode';
import { toastErrors } from '@core/Composables/useFormErrors';
import FieldError from '@core/Components/Common/FieldError.vue';

const props = defineProps({
    equipment: { type: Object,   default: null },   // 있으면 수정, 없으면 등록
    users:     { type: Array,    default: () => [] },   // 설비담당자 선택지 ( 사용자관리의 사용자 · 11-19 )
    canWrite:  { type: Boolean,  default: false },
    onSaved:   { type: Function, default: null },
});
const emit = defineEmits(['close']);

const isEdit       = computed(() => !!props.equipment?.equipment_idx);
const processCount = computed(() => props.equipment?.process_count ?? 0);

const src  = props.equipment ?? {};
const form = reactive({
    equipment_idx:  src.equipment_idx ?? null,
    equipment_code: src.equipment_code ?? '',
    equipment_name: src.equipment_name ?? '',
    line_code:      src.line_code ?? '',
    plc_code:       src.plc_code ?? '',
    manager_idx:     src.manager_idx ?? '',
    sub_manager_idx: src.sub_manager_idx ?? '',
    purchase_date:   src.purchase_date ?? '',
    purchase_cost:   src.purchase_cost !== null && src.purchase_cost !== undefined ? String(Number(src.purchase_cost)) : '',
    check_cycle:     src.check_cycle ?? 'NONE',
    check_base:      src.check_base ?? '',
    is_use:         src.is_use ?? 'Y',
    remark:         src.remark ?? '',
});

// ---- 라인 · PLC 코드 ( 11-25 ) ----
const page    = usePage();
const isAdmin = computed(() => Number(page.props.auth?.user?.user_level ?? 99) <= 1);   // 서버 EquipmentController::isAdmin 과 같은 기준
const { options: codeOptions, loading: lineLoading } = useCommonCode(['EQUIPMENT_LINE']);
const lineOptions = computed(() => {
    const opts = [{ value: '', label: '( 없음 )' }, ...codeOptions('EQUIPMENT_LINE')];
    // 지금 값이 미사용 코드면 표시용으로 붙인다
    if (form.line_code && !lineLoading.value && !opts.some(o => o.value === form.line_code)) opts.push({ value: form.line_code, label: `${form.line_code} ( 미사용 )` });
    return opts;
});

// ---- 관리 항목 선택지 ( 11-19 ) — 점검 기준 · 기준날짜 칸은 CheckCycleField ( 12-01 ) ----
// 지금 담당자가 미사용 · 퇴사 등으로 목록에 없으면 표시용으로 붙인다
const withCurrent = (list, idx, name) => idx && !list.some(o => Number(o.value) === Number(idx)) ? [...list, { value: idx, label: `${name ?? idx} ( 미사용 )` }] : list;
const baseUsers      = computed(() => props.users.map(u => ({ value: u.account_idx, label: u.user_name || u.user_id })));
const userOptions    = computed(() => [{ value: '', label: '— 없음 —' }, ...withCurrent(baseUsers.value, src.manager_idx, src.manager_name)]);
const subUserOptions = computed(() => [{ value: '', label: '— 없음 —' }, ...withCurrent(baseUsers.value, src.sub_manager_idx, src.sub_manager_name)
    .filter(o => !form.manager_idx || Number(o.value) !== Number(form.manager_idx))]);   // ( 정 )으로 고른 사람은 뺀다
const errors   = ref({});
const errorMsg = ref('');
toastErrors(errorMsg);   // 오류 문구는 Toast ( 12-11 )
const saving   = ref(false);

async function save() {
    saving.value = true;
    errors.value = {};
    errorMsg.value = '';
    try {
        const { data } = await window.axios.post(route('config.equipment.save'), {
            ...form,
            manager_idx:     form.manager_idx === '' ? null : Number(form.manager_idx),
            sub_manager_idx: form.sub_manager_idx === '' ? null : Number(form.sub_manager_idx),
            purchase_date:   form.purchase_date || null,
            purchase_cost:   form.purchase_cost === '' ? null : form.purchase_cost,
            check_base:      form.check_cycle === 'NONE' ? null : (form.check_base || null),
            line_code:       form.line_code || null,
            plc_code:        isAdmin.value ? (form.plc_code || null) : undefined,   // 관리자가 아니면 보내지 않는다 ( 서버도 무시 )
        });
        props.onSaved?.(data.equipment);
        emit('close');
    } catch (e) {
        if (e.response?.status === 422)      errors.value = e.response.data.errors || {};
        else if (e.response?.status === 403) errorMsg.value = '저장 권한이 없습니다.';
        else if (e.response?.status === 404) errorMsg.value = '설비를 찾을 수 없습니다. 목록을 새로고침하세요.';
        else                                 errorMsg.value = '저장에 실패했습니다.';
    } finally {
        saving.value = false;
    }
}
</script>
