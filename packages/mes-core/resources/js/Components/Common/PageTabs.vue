<!-- 화면 탭 ( 12-14 · 공통 부품 ) — 화면 맨 위 폴더 모양 탭 ( 현물수정관리 모양 · 밑줄 탭을 이것으로 통일 )
     - tabs = [{ key, label }] · v-model = 고른 key ( 바꿀 때 할 일이 있으면 @update:model-value 로 받는다 )
     - 슬롯 #label="{ tab }" : 탭 글자 옆 배지 ( 「부족 3」 · 대기 건수 등 — 기본은 label 만 )
     - 기본 슬롯 : 탭 줄 오른쪽 끝 ( 안내 문구 등 · ml-auto )
     - 순서 : 탭 → 검색 → 목록 ( style-guide.md ) -->
<template>
    <div class="flex items-end gap-0.5 border-b border-gray-300 shrink-0 mb-2">
        <button v-for="t in tabs" :key="t.key" type="button" class="h-9 px-5 -mb-px rounded-t border text-[13px] whitespace-nowrap"
            :class="modelValue === t.key ? 'bg-white border-gray-300 border-b-white font-semibold text-gray-800' : 'bg-gray-100 border-transparent border-b-gray-300 text-gray-500 hover:bg-gray-200'"
            @click="modelValue !== t.key && emit('update:modelValue', t.key)">
            <slot name="label" :tab="t">{{ t.label }}</slot>
        </button>
        <div v-if="$slots.default" class="ml-auto self-center pl-3 min-w-0 truncate">
            <slot />
        </div>
    </div>
</template>

<script setup>
defineProps({
    tabs:       { type: Array, required: true },
    modelValue: { type: [String, Number], default: null },
});
const emit = defineEmits(['update:modelValue']);
</script>
