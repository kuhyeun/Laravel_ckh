<!-- 계측기 등록 / 수정 ( 12-01 · 계측기 관리 ) — 모달 본체 · 정보만 ( 점검 이력은 목록 행을 누르면 열리는 GaugeCheckModal )
     - gauge prop 이 있으면 수정 ( 서버 show 로 다시 읽음 ) · 없으면 등록 — 저장하면 닫는다
     - 관리번호는 비우면 자동( GA-0001 )
     - 점검 기준 · 기준날짜 : 설비관리와 같은 칸( CheckCycleField ) -->
<template>
    <div class="mt-3 text-sm">

        <div class="grid grid-cols-3 gap-x-4 gap-y-3">
            <FormField label="관리번호" hint="비우면 자동" :error="errors.gauge_no">
                <BaseInput v-model="form.gauge_no" class="w-full" placeholder="예: GA-0001" :disabled="!canWrite" />
            </FormField>
            <FormField label="계측기명" required class="col-span-2" :error="errors.gauge_name">
                <BaseInput v-model="form.gauge_name" class="w-full" placeholder="예: 디지털 버니어캘리퍼스" :disabled="!canWrite" />
            </FormField>
            <FormField label="규격 · 모델" :error="errors.model">
                <BaseInput v-model="form.model" class="w-full" :disabled="!canWrite" />
            </FormField>
            <FormField label="제조사" :error="errors.maker">
                <BaseInput v-model="form.maker" class="w-full" :disabled="!canWrite" />
            </FormField>
            <FormField label="시리얼번호" :error="errors.serial_no">
                <BaseInput v-model="form.serial_no" class="w-full" :disabled="!canWrite" />
            </FormField>
            <FormField label="측정 범위" :error="errors.measure_range">
                <BaseInput v-model="form.measure_range" class="w-full" placeholder="예: 0 ~ 150mm" :disabled="!canWrite" />
            </FormField>
            <FormField label="정밀도" :error="errors.accuracy">
                <BaseInput v-model="form.accuracy" class="w-full" placeholder="예: 0.01mm" :disabled="!canWrite" />
            </FormField>
            <FormField label="사용 위치" :error="errors.location">
                <BaseInput v-model="form.location" class="w-full" placeholder="예: 품질실" :disabled="!canWrite" />
            </FormField>
            <FormField label="사용 설비" :error="errors.equipment_idx">
                <BaseSelect v-model="form.equipment_idx" :options="equipmentOptions" class="w-full" :disabled="!canWrite" />
            </FormField>
            <FormField label="담당자" :error="errors.manager_idx">
                <UserSelect v-model="form.manager_idx" :users="managerUsers" empty-label="( 없음 )" class="w-full" :disabled="!canWrite" />
            </FormField>
            <FormField label="구입일" :error="errors.purchase_date">
                <BaseDatePicker v-model="form.purchase_date" class="w-full" :disabled="!canWrite" />
            </FormField>
            <!-- 점검 기준 · 기준날짜 ( 설비관리와 같은 칸 ) -->
            <CheckCycleField v-model:cycle="form.check_cycle" v-model:base="form.check_base" :disabled="!canWrite" :errors="{ cycle: errors.check_cycle, base: errors.check_base }" class="col-span-2" />
            <div class="flex items-end pb-3">
                <BaseCheckbox variant="switch" v-model="form.is_use" true-value="Y" false-value="N" :disabled="!canWrite">{{ form.is_use === 'Y' ? '사용' : '미사용' }}</BaseCheckbox>
            </div>
            <FormField label="비고" class="col-span-3">
                <BaseInput v-model="form.remark" class="w-full" maxlength="500" :disabled="!canWrite" />
            </FormField>
        </div>
        <ModalFooter>
            <BaseButton variant="secondary" size="sm" @click="$emit('close')">{{ canWrite ? '취소' : '닫기' }}</BaseButton>
            <BaseButton v-if="canWrite" variant="primary" size="sm" :disabled="saving" @click="save">{{ isEdit ? '저장' : '등록' }}</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import BaseCheckbox from '@core/Components/Base/BaseCheckbox.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import FormField from '@core/Components/Common/FormField.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import UserSelect from '@core/Components/Common/UserSelect.vue';
import CheckCycleField from '@core/Components/Common/CheckCycleField.vue';
import { toastErrors } from '@core/Composables/useFormErrors';

const props = defineProps({
    gauge:    { type: Object,   default: null },   // 목록 행 ( gauge_idx ) — 있으면 수정
    opts:     { type: Object,   default: () => ({}) },   // formData ( users · equipments · types · results )
    canWrite: { type: Boolean,  default: false },
    onSaved:  { type: Function, default: null },   // 저장 후 ( { gauge_idx, gauge_no }, 새로 등록 여부 )
});
const emit = defineEmits(['close']);

const gaugeIdx = ref(props.gauge?.gauge_idx ?? null);
const isEdit   = computed(() => !!gaugeIdx.value);

const form = reactive({ gauge_no: '', gauge_name: '', model: '', maker: '', serial_no: '', measure_range: '', accuracy: '', location: '',
    equipment_idx: '', manager_idx: '', purchase_date: '', check_cycle: 'NONE', check_base: '', is_use: 'Y', remark: '' });
const info   = reactive({ equipment_name: null, manager_name: null });
const DEFAULTS = { is_use: 'Y', check_cycle: 'NONE' };

function fill(g) {
    Object.keys(form).forEach(k => { form[k] = g[k] === null || g[k] === undefined ? (DEFAULTS[k] ?? '') : g[k]; });
    Object.assign(info, { equipment_name: g.equipment_name, manager_name: g.manager_name });
}

const equipmentOptions = computed(() => {
    const list = [{ value: '', label: '( 없음 )' }, ...(props.opts.equipments ?? []).map(e => ({ value: e.equipment_idx, label: `${e.equipment_name} [${e.equipment_code}]` }))];
    if (form.equipment_idx && !list.some(o => Number(o.value) === Number(form.equipment_idx))) list.push({ value: form.equipment_idx, label: `${info.equipment_name ?? form.equipment_idx} ( 미사용 )` });
    return list;
});
// 담당자 : 지금 값이 고르기 목록에 없으면( 미사용 · 시스템 계정 ) 이름에 ( 미사용 )을 붙여 보인다
const managerUsers = computed(() => {
    const list = props.opts.users ?? [];
    return form.manager_idx && !list.some(u => Number(u.account_idx) === Number(form.manager_idx))
        ? [...list, { account_idx: form.manager_idx, user_name: `${info.manager_name ?? form.manager_idx} ( 미사용 )` }] : list;
});

// ---- 정보 저장 ----
const errors   = ref({});
const errorMsg = ref('');
toastErrors(errorMsg);   // 오류 문구는 Toast ( 12-11 )
const saving   = ref(false);
const failMsg  = (e, fallback) => e.response?.status === 403 ? '권한이 없습니다.' : (e.response?.status === 404 ? '계측기를 찾을 수 없습니다. 목록을 새로고침하세요.' : fallback);

async function save() {
    saving.value = true; errors.value = {}; errorMsg.value = '';
    try {
        const { data } = await window.axios.post(route('equip.gauge.save'), {
            ...form, gauge_idx: gaugeIdx.value,
            equipment_idx: form.equipment_idx === '' ? null : Number(form.equipment_idx),
            manager_idx: form.manager_idx === '' || form.manager_idx === null ? null : Number(form.manager_idx),
            purchase_date: form.purchase_date || null,
            check_base: form.check_cycle === 'NONE' ? null : (form.check_base || null),
        });
        props.onSaved?.(data.gauge, !isEdit.value);
        emit('close');
    } catch (e) {
        if (e.response?.status === 422) errors.value = e.response.data.errors || {};
        else errorMsg.value = failMsg(e, '저장에 실패했습니다.');
    } finally {
        saving.value = false;
    }
}

onMounted(async () => {
    if (!isEdit.value) return;
    fill(props.gauge);
    try { fill((await window.axios.get(route('equip.gauge.show', gaugeIdx.value))).data.gauge); } catch (e) { errorMsg.value = failMsg(e, '계측기 정보를 불러오지 못했습니다.'); }
});
</script>
