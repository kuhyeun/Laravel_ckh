<!-- 입력 칸 한 개 ( 공통 · 11-23 ) — 라벨 + 칸( 슬롯 ) + 오류 문구 · 스타일 가이드 「칸 · 라벨 · 필수 · 오류」
     <FormField label="품번" required :error="errors.item_code">
         <BaseInput v-model="form.item_code" class="w-full" />
     </FormField>
     - error : 서버 422 의 그 칸 배열( errors.x ) 또는 문구 — 첫 줄을 Toast 로 + 이 칸에 포커스 + 칸 테두리 빨강 ( 12-11 · 칸 아래 글씨 없음 · fieldErrorBus )
               고치기 시작하면( input · change ) 빨강을 끈다
     - hint  : 라벨 옆 작은 회색 글자 ( 예 : '비우면 자동' )
     - 슬롯 help : 칸 아래 안내 ( 오류가 없을 때도 보이는 회색 글자 등 )
     - 슬롯 label-extra : 라벨 옆 작은 단추 등 ( 12-02 · 예 : 규격의 Φ 넣기 SymbolInsert )
     - 바깥 class 는 이 칸( div )에 붙는다 ( col-span-2 등 ) -->
<template>
    <div ref="root" data-form-field :class="{ 'field-has-error': showError }" @input="dismissed = true" @change="dismissed = true">
        <!-- label-extra 는 <label> 바깥에 ( 12-02 — 안에 두면 label 이 그 단추를 제 컨트롤로 삼아 라벨 글자 hover · 클릭이 단추로 갔다 ) -->
        <div v-if="label && $slots['label-extra']" class="flex items-center gap-1.5 mb-1">
            <label class="text-[13px] text-black font-medium">
                {{ label }}<span v-if="required" class="text-red-500"> *</span><span v-if="hint" class="ml-1 text-xs font-normal text-gray-400">{{ hint }}</span>
            </label>
            <slot name="label-extra" />
        </div>
        <label v-else-if="label" class="block text-[13px] text-black font-medium mb-1">
            {{ label }}<span v-if="required" class="text-red-500"> *</span><span v-if="hint" class="ml-1 text-xs font-normal text-gray-400">{{ hint }}</span>
        </label>
        <slot />
        <slot name="help" />
    </div>
</template>

<script setup>
import { computed, ref, watch, onMounted } from 'vue';
import { errorSeq, field as reportField } from '@core/Utils/fieldErrorBus';

const props = defineProps({
    label:    { type: String,  default: '' },
    required: { type: Boolean, default: false },
    error:    { type: [String, Array], default: '' },   // errors.x ( 배열 ) 또는 문구
    hint:     { type: String,  default: '' },
});
const errorText = computed(() => (Array.isArray(props.error) ? props.error[0] : props.error) || '');

// 오류 → Toast · 포커스 ( 12-11 ) — 같은 문구라도 서버가 새 배열을 주면 다시 알린다
const root      = ref(null);
const dismissed = ref(false);
const showError = computed(() => !!errorText.value && !dismissed.value);
function report() {
    dismissed.value = false;
    if (errorText.value) reportField(root.value, props.label, () => (dismissed.value ? '' : errorText.value));
}
watch([() => props.error, errorSeq], report, { flush: 'post' });
onMounted(() => { if (errorText.value) report(); });
</script>

<style>
/* 오류 칸 테두리 ( 12-11 · 글씨 대신 ) — 칸 안의 입력 요소 */
.field-has-error input:not([type=checkbox]):not([type=radio]),
.field-has-error select,
.field-has-error textarea,
.field-has-error .base-select,
.field-has-error .base-input,
.field-has-error .field-ctl {
    border-color: #f87171 !important;
    box-shadow: 0 0 0 1px #f87171;
}
</style>
