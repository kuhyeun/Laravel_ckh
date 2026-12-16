<!-- 소요 입력 ( BOM 자재 줄 · 대체 자재 — BOM관리 · 수주 자재 창 ) — 소요량 / 생산 가능 수량 전환 ( 11-11 회의 · 11-12 )
     - v-model:qty   = 소요량 ( 제품 1개에 드는 양 )
     - v-model:yield = 생산 가능 수량 ( 자재 1개로 제품 N개 ) — null = 소요량 방식 / '' · 숫자 = 생산 가능 수량 방식
     - 둘 중 하나만 넣는다 : 왼쪽 단추로 방식을 바꾼다 [제품당 ⇄] ↔ [자재당 ⇄] · 생산 가능 수량이면 필요량 = 올림( 수량 ÷ N ) ( Utils/materialNeed )
     - 방식을 바꿔도 값은 섞지 않는다 ( 11-12 ) : 생산 가능 수량으로 저장된 줄을 소요량으로 바꾸면 빈 칸( 1 ÷ N 을 보여 주지 않는다 )
       · 바꿨다가 돌아오면 그 방식에 넣어 둔 값이 그대로 ( 이 칸이 기억한다 )
     - 글자 ( 12-16 · 전에는 개당 / 1개로 ) : 제품당 2 EA 사용 / 자재당 12 개 생산 · unit = 자재 단위( 없으면 「사용」만 ) -->
<template>
    <div class="flex items-center gap-1">
        <button type="button" class="shrink-0 h-[30px] w-[62px] inline-flex items-center justify-center gap-1 rounded border text-[12px] leading-none transition-colors disabled:opacity-60"
            :class="yieldMode ? 'border-violet-300 bg-violet-50 text-violet-700' : 'border-gray-300 bg-white text-gray-600 hover:bg-gray-50'"
            :disabled="disabled"
            :title="yieldMode ? '자재 1개로 만드는 제품 수 ( 필요량 = 수량 ÷ 이 값을 올림 ). 누르면 제품당으로 바꿉니다' : '제품 1개에 드는 자재 양. 누르면 자재당( 자재 1개로 만드는 제품 수 )으로 바꿉니다'"
            @click="toggle">{{ yieldMode ? '자재당' : '제품당' }}<ArrowsRightLeftIcon v-if="!disabled" class="w-3 h-3" /></button>
        <BaseInput v-if="yieldMode" :model-value="yieldQty" type="number" min="0" size="md" class="flex-1 min-w-0 text-right" placeholder="제품 수" :disabled="disabled"
            @update:modelValue="v => emit('update:yield', v ?? '')" />
        <BaseInput v-else :model-value="qty" type="number" min="0" size="md" class="flex-1 min-w-0 text-right" placeholder="소요" :disabled="disabled"
            @update:modelValue="v => emit('update:qty', v)" />
        <span class="shrink-0 w-[54px] truncate text-[11px] text-gray-500" :title="suffix">{{ suffix }}</span>
    </div>
</template>

<script setup>
import { computed } from 'vue';
import { ArrowsRightLeftIcon } from '@heroicons/vue/24/outline';
import BaseInput from '@core/Components/Base/BaseInput.vue';

const props = defineProps({
    qty:      { type: [Number, String], default: '' },
    yield:    { type: [Number, String], default: null },
    unit:     { type: String, default: '' },   // 자재 단위 ( 제품당 2 EA 사용 )
    disabled: { type: Boolean, default: false },
});
const emit = defineEmits(['update:qty', 'update:yield']);

const yieldMode = computed(() => props.yield !== null && props.yield !== undefined);
const suffix    = computed(() => yieldMode.value ? '개 생산' : `${props.unit ?? ''} 사용`.trim());
const yieldQty  = computed(() => props.yield ?? '');

// 다른 방식에 넣어 둔 값 ( 바꿨다가 돌아오면 되살린다 )
//   생산 가능 수량으로 불러온 줄의 qty 는 서버가 넣은 1 ÷ N — 소요량 값이 아니므로 기억하지 않는다 ( 소요량으로 바꾸면 빈 칸 )
let keptQty   = yieldMode.value ? '' : props.qty;
let keptYield = '';

function toggle() {
    if (yieldMode.value) {
        keptYield = props.yield ?? '';
        emit('update:yield', null);
        emit('update:qty', keptQty ?? '');
    } else {
        keptQty = props.qty ?? '';
        emit('update:yield', keptYield ?? '');
    }
}
</script>
