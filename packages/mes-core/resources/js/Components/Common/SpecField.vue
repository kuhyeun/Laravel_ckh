<!-- 규격 칸 한 덩어리 ( 12-02 ) — 라벨「규격」 + Φ 넣기( SymbolInsert ) + 입력 칸 + 오류
     <SpecField v-model="form.spec" :error="errors.spec" can-create :disabled="!canWrite" />          — 코드관리 규격에서 찾기( SpecPicker · 기본 )
     <SpecField v-model="form.spec" :error="errors.spec" plain placeholder="예: D6 x 50L" />           — 그냥 글자 칸( BaseInput · 공구 등 )
     - 바깥 class 는 칸( FormField )에 ( col-span-2 등 ) · 그 밖의 속성( can-create · disabled · placeholder · size · options … )은 입력 칸에
     - 라벨 · 기호 바꾸기 : label="절단 치수" · symbol="×" -->
<template>
    <FormField :label="label" :required="required" :error="error" :hint="hint" :class="attrs.class">
        <template #label-extra><SymbolInsert :symbol="symbol" :disabled="off" /></template>
        <BaseInput v-if="plain" :model-value="modelValue" v-bind="inner" class="w-full" @update:model-value="v => emit('update:modelValue', v)" />
        <SpecPicker v-else :model-value="modelValue" v-bind="inner" @update:model-value="v => emit('update:modelValue', v)" />
        <template v-if="$slots.help" #help><slot name="help" /></template>
    </FormField>
</template>

<script setup>
import { computed, useAttrs } from 'vue';
import FormField from '@core/Components/Common/FormField.vue';
import SymbolInsert from '@core/Components/Common/SymbolInsert.vue';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import SpecPicker from '@core/Components/Config/SpecPicker.vue';

defineOptions({ inheritAttrs: false });
defineProps({
    modelValue: { type: String,  default: '' },
    label:      { type: String,  default: '규격' },
    required:   { type: Boolean, default: false },
    error:      { type: [String, Array], default: '' },
    hint:       { type: String,  default: '' },
    symbol:     { type: String,  default: 'Φ' },
    plain:      { type: Boolean, default: false },   // true = BaseInput ( 코드관리 규격 찾기 없이 )
});
const emit  = defineEmits(['update:modelValue']);
const attrs = useAttrs();
// class · style 은 칸에, 나머지는 입력 칸에
const inner = computed(() => { const { class: _c, style: _s, ...rest } = attrs; return rest; });
const off   = computed(() => attrs.disabled === '' || !!attrs.disabled);
</script>
