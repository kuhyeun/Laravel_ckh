<!-- 품목 표시 ( 12-16 ) — 앞 글자는 진하게 · 대괄호 안은 흐리게 · 순서는 시스템 설정 「품목 표시형식」
     item : item_code · item_name 이 있는 줄 · 글자만 필요하면( title · 그리드 · 문장 ) Utils/format.js itemLabel()
     <ItemName :item="l" class="font-medium" /> -->
<template>
    <span>{{ parts.main }}<span v-if="parts.sub" class="font-normal text-gray-500"> [{{ parts.sub }}]</span></span>
</template>

<script setup>
import { computed } from 'vue';
import { itemParts } from '@core/Utils/format';

const props = defineProps({ item: { type: Object, default: null } });
const parts = computed(() => itemParts(props.item));
</script>
