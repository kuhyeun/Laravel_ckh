<!-- 공구 등록 / 수정 ( 11-30 · 공구 관리 ) — 모달 본체
     - tool prop 이 있으면 수정 ( 서버 show 로 다시 읽음 ), 없으면 등록 — 정보만 ( 12-01 · 재고 · 입출고는 목록 행을 누르면 열리는 ToolDetailModal )
     - 공구코드는 비우면 자동( TL-0001 ) · 품번은 품목 · 공구 전체에서 하나
     - 적정 재고 = 품목 안전재고 칸 — 현재고가 이보다 적으면 목록에서 빨갛게 · 구매요청 기본 수량
     - 주 구매처 ( 11-30 ) : 품목 거래처의 주 거래처 — 발주 창에서 고른 구매처가 이것과 다르면 「구매처가 다릅니다」
     - 삭제 없음 : 사용 여부로 내림 -->
<template>
    <div class="mt-3 text-sm">

        <div class="grid grid-cols-2 gap-x-4 gap-y-3">
            <FormField label="공구코드" hint="비우면 자동" :error="errors.item_code">
                <BaseInput v-model="form.item_code" class="w-full" placeholder="예: TL-0001" :disabled="!canWrite" />
            </FormField>
            <FormField label="공구명" required :error="errors.item_name">
                <BaseInput v-model="form.item_name" class="w-full" :disabled="!canWrite" />
            </FormField>
            <SpecField v-model="form.spec" :error="errors.spec" plain placeholder="예: D6 x 50L" :disabled="!canWrite" />
            <FormField label="단위" required :error="errors.spec_unit">
                <UnitSelect v-model="form.spec_unit" :disabled="!canWrite" empty-hint />
            </FormField>
            <FormField label="분류" hint="코드관리 TOOL_GROUP" :error="errors.tool_group">
                <BaseSelect v-model="form.tool_group" :options="groupOptions" class="w-full" :disabled="!canWrite" />
            </FormField>
            <FormField label="주 사용 설비" :error="errors.equipment_idx">
                <BaseSelect v-model="form.equipment_idx" :options="equipmentOptions" class="w-full" :disabled="!canWrite" />
            </FormField>
            <FormField label="적정 재고" hint="모자라면 목록에 빨갛게" :error="errors.safety_stock">
                <BaseInput v-model="form.safety_stock" type="number" min="0" class="w-full text-right" placeholder="0" :disabled="!canWrite" />
            </FormField>
            <FormField label="구매 단가" hint="원 · 발주 기본 단가" :error="errors.std_buy_price">
                <BaseInput v-model="form.std_buy_price" type="number" min="0" class="w-full text-right" placeholder="0" :disabled="!canWrite" />
            </FormField>
            <FormField label="주 구매처" hint="발주 때 구매처 확인" :error="errors.partner_idx">
                <PartnerSelect v-model="form.partner_idx" :options="partnerOptions" placeholder="( 없음 )" :current="form.partner_idx ? { partner_name: tool?.partner_name } : null" :disabled="!canWrite" />
            </FormField>
            <FormField label="보관 위치" :error="errors.location">
                <BaseInput v-model="form.location" class="w-full" maxlength="100" placeholder="예: 공구실 A-3" :disabled="!canWrite" />
            </FormField>
            <div class="col-span-2">
                <BaseCheckbox variant="switch" v-model="form.is_use" true-value="Y" false-value="N" :disabled="!canWrite">
                    {{ form.is_use === 'Y' ? '사용' : '미사용' }}
                </BaseCheckbox>
            </div>
            <FormField label="비고" class="col-span-2">
                <textarea v-model="form.remark" rows="2" class="base-input w-full" :class="!canWrite ? 'resize-none' : 'resize-y'" :disabled="!canWrite"></textarea>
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
import BaseCheckbox from '@core/Components/Base/BaseCheckbox.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import FormField from '@core/Components/Common/FormField.vue';
import SpecField from '@core/Components/Common/SpecField.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import UnitSelect from '@core/Components/Common/UnitSelect.vue';
import PartnerSelect from '@core/Components/Common/PartnerSelect.vue';
import { useCommonCode } from '@core/Composables/useCommonCode';
import { toastErrors } from '@core/Composables/useFormErrors';

const props = defineProps({
    tool:       { type: Object,   default: null },   // 목록 행 ( item_idx ) — 있으면 수정
    equipments: { type: Array,    default: () => [] },
    partners:   { type: Array,    default: () => [] },   // 구매처 ( 사용 중 · 구매처 구분 )
    canWrite:   { type: Boolean,  default: false },
    onSaved:    { type: Function, default: null },
});
const emit = defineEmits(['close']);

const isEdit = computed(() => !!props.tool?.item_idx);
const blank  = () => ({ item_idx: null, item_code: '', item_name: '', spec: '', spec_unit: 'EA', tool_group: '', equipment_idx: '', partner_idx: '', safety_stock: '', std_buy_price: '', location: '', is_use: 'Y', remark: '' });
const partnerOptions = computed(() => [{ partner_idx: '', partner_code: '', partner_name: '( 없음 )' }, ...props.partners]);
const form   = reactive(blank());

function fill(t) {
    Object.assign(form, {
        item_idx: t.item_idx, item_code: t.item_code ?? '', item_name: t.item_name ?? '', spec: t.spec ?? '', spec_unit: t.spec_unit ?? 'EA',
        tool_group: t.tool_group ?? '', equipment_idx: t.equipment_idx ?? '', partner_idx: t.partner_idx ?? '', location: t.location ?? '', is_use: t.is_use ?? 'Y', remark: t.remark ?? '',
        safety_stock: t.safety_stock ? String(t.safety_stock) : '', std_buy_price: t.std_buy_price ? String(t.std_buy_price) : '',
    });
}

// ---- 선택지 ----
const { options: codeOptions, loading: codeLoading } = useCommonCode(['TOOL_GROUP']);
const groupOptions = computed(() => {
    const opts = [{ value: '', label: '( 없음 )' }, ...codeOptions('TOOL_GROUP')];
    if (form.tool_group && !codeLoading.value && !opts.some(o => o.value === form.tool_group)) opts.push({ value: form.tool_group, label: `${form.tool_group} ( 미사용 )` });
    return opts;
});
const equipmentOptions = computed(() => {
    const opts = [{ value: '', label: '( 없음 )' }, ...props.equipments.map(e => ({ value: e.equipment_idx, label: `${e.equipment_name} [${e.equipment_code}]` }))];
    if (form.equipment_idx && !opts.some(o => Number(o.value) === Number(form.equipment_idx))) opts.push({ value: form.equipment_idx, label: `${props.tool?.equipment_name ?? form.equipment_idx} ( 미사용 )` });
    return opts;
});

const errors   = ref({});
const errorMsg = ref('');
toastErrors(errorMsg);   // 오류 문구는 Toast ( 12-11 )
const saving   = ref(false);

async function save() {
    saving.value = true;
    errors.value = {};
    errorMsg.value = '';
    try {
        const { data } = await window.axios.post(route('equip.tool.save'), {
            ...form,
            equipment_idx: form.equipment_idx === '' ? null : Number(form.equipment_idx),
            partner_idx:   form.partner_idx === '' || form.partner_idx === null ? null : Number(form.partner_idx),
            safety_stock:  form.safety_stock === '' ? null : form.safety_stock,
            std_buy_price: form.std_buy_price === '' ? null : form.std_buy_price,
            tool_group:    form.tool_group || null,
        });
        props.onSaved?.(data.tool);
        emit('close');
    } catch (e) {
        if (e.response?.status === 422)      errors.value = e.response.data.errors || {};
        else if (e.response?.status === 403) errorMsg.value = '저장 권한이 없습니다.';
        else if (e.response?.status === 404) errorMsg.value = '공구를 찾을 수 없습니다. 목록을 새로고침하세요.';
        else                                 errorMsg.value = '저장에 실패했습니다.';
    } finally {
        saving.value = false;
    }
}

onMounted(async () => {
    if (!isEdit.value) return;
    fill(props.tool);
    try {
        const { data } = await window.axios.get(route('equip.tool.show', props.tool.item_idx));
        fill(data.tool);
    } catch (e) {
        errorMsg.value = e.response?.status === 404 ? '공구를 찾을 수 없습니다. 목록을 새로고침하세요.' : '공구 정보를 불러오지 못했습니다.';
    }
});
</script>
