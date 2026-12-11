<!-- 선택한 것 목록 ( 12-11 · 공통 부품 ) — 큰 창 오른쪽 · 왼쪽 PickTable 에서 누른 줄이 담긴다 ( 체크박스 대신 · style-guide §5-1 · 01-공통컴포넌트.md CMP-18 )
     - items = 담긴 줄 그대로 ( 왼쪽이 검색 · 더 불러오기로 바뀌어도 남는다 ) · 한 줄 = 제목( title ) + 아래 작은 글( sub ) 또는 슬롯 #item
     - ✕ = remove( item ) · [모두 빼기] = clear · locked 면 빼기 없음 ( 보기만 )
     - 넣기 버튼은 화면의 ModalFooter 에 ( [선택한 것 … ( n )] ) — 이 부품은 목록만 -->
<template>
    <div class="flex flex-col min-h-0 border rounded bg-white">
        <div class="flex items-center px-2 py-1.5 border-b bg-gray-50/70 shrink-0">
            <span class="text-xs font-semibold text-gray-600">{{ heading }} <span class="text-gray-400">( {{ items.length }} )</span></span>
            <div class="flex-1"></div>
            <button v-if="!locked && items.length" type="button" class="text-xs text-gray-400 hover:text-red-500" @click="emit('clear')">모두 빼기</button>
        </div>
        <div class="flex-1 min-h-0 overflow-y-auto">
            <p v-if="!items.length" class="px-2 py-6 text-center text-xs text-gray-400">{{ emptyText }}</p>
            <div v-for="(it, i) in items" :key="keyOf(it, i)" class="flex items-start gap-1 px-2 py-1.5 border-b border-gray-100 text-xs">
                <div class="flex-1 min-w-0">
                    <slot name="item" :item="it" :index="i">
                        <p class="truncate font-medium" :title="title?.(it) ?? null">{{ title?.(it) }}</p>
                        <p v-if="sub" class="truncate text-gray-400" :title="sub(it) || null">{{ sub(it) }}</p>
                    </slot>
                </div>
                <button v-if="!locked" type="button" class="shrink-0 px-1 text-gray-400 hover:text-red-500" title="빼기" @click="emit('remove', it)">✕</button>
            </div>
        </div>
    </div>
</template>

<script setup>
const props = defineProps({
    items:     { type: Array,  default: () => [] },
    itemKey:   { type: [String, Function], default: null },   // 칸 이름 또는 item → 키
    title:     { type: Function, default: null },             // item → 굵은 첫 줄
    sub:       { type: Function, default: null },             // item → 아래 작은 글
    heading:   { type: String,  default: '선택한 것' },
    emptyText: { type: String,  default: '왼쪽 줄을 누르면 여기에 담깁니다.' },
    locked:    { type: Boolean, default: false },
});
const emit = defineEmits(['remove', 'clear']);
const keyOf = (it, i) => props.itemKey ? (typeof props.itemKey === 'function' ? props.itemKey(it) : it[props.itemKey]) : i;
</script>
