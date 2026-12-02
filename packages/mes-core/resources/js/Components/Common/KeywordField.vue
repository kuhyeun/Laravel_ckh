<!-- 검색 조건 + 검색어 ( 12-02 · 검색바 SearchBar 와 같은 모양 ) — 검색바 밖( 패널 · 창 안 목록 )의 검색 칸은 이것을 쓴다
     - 조건 : 통합검색( '' ) + fields [{ value, label }] · v-model:field
     - 검색어 : placeholder 는 늘 「검색어를 입력하세요」( 무엇을 찾는지는 조건 칸이 말한다 ) · v-model · Enter → enter
     - 서버 목록 : keyword + search_field 를 그대로 보낸다 ( SearchesKeyword::applyKeyword ) / 화면 목록 : matchKeyword( 줄, 검색어, 조건, { 조건: 줄 → 글자 } ) -->
<template>
    <div class="inline-flex items-center gap-1.5">
        <BaseSelect :model-value="field" :options="options" :size="size" :class="selectClass" @update:model-value="v => emit('update:field', v ?? '')" />
        <BaseInput ref="inputRef" :model-value="modelValue" :size="size" :class="inputClass" placeholder="검색어를 입력하세요"
            @update:model-value="v => emit('update:modelValue', v)" @keyup.enter="emit('enter')" />
    </div>
</template>

<script setup>
import { ref, computed } from 'vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import BaseInput from '@core/Components/Base/BaseInput.vue';

const props = defineProps({
    modelValue:  { type: String, default: '' },
    field:       { type: String, default: '' },
    fields:      { type: Array,  default: () => [] },   // [{ value, label }]
    size:        { type: String, default: 'md' },
    selectClass: { type: String, default: 'w-32 shrink-0' },
    inputClass:  { type: String, default: 'w-56' },
});
const emit = defineEmits(['update:modelValue', 'update:field', 'enter']);
const inputRef = ref(null);
// 큰 찾기 창 등에서 열자마자 검색어 칸에 커서
defineExpose({ focus: () => inputRef.value?.focus() });
const options = computed(() => [{ value: '', label: '통합검색' }, ...props.fields]);
</script>
