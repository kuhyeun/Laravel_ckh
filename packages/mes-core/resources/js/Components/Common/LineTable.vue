<!-- 입력 줄 표의 겉틀 ( 12-16 · 공통 부품 ) — 등록 창의 품목 · 공정 · 거래처처럼 줄마다 칸에 직접 넣는 표
     - 이 부품이 그리는 것 : 테두리 · 열 너비 · 머리글( 필수 * ) · 열 구분 세로줄 · 줄 사이 선 · 빈 목록 안내 · 가로 스크롤
       줄( <tr> )과 칸( <td> )은 화면이 기본 슬롯에 그대로 쓴다 — 입력 · 오류 · 끌어서 순서 바꾸기는 화면마다 다르다
     - columns : { key, label, width( 'w-24' · 없으면 남는 폭 ), align( left · right · 기본 center · 머리글만 ), required, title( 머리 설명 ), note( 머리글 옆 흐린 안내 ), show( false 면 숨김 ) }
       열을 숨기면 줄의 그 <td> 도 같은 조건으로 v-if · 순서도 맞춘다
     - 열 개수는 여기서 센다 → 슬롯 #foot="{ span }" 으로 받아 colspan 에 쓴다 ( 손으로 세다 어긋나면 오른쪽에 빈 열이 생긴다 )
     - 머리글에 체크박스 · 버튼을 넣을 때는 슬롯 #head-키이름
     - 세로로 길면 class="max-h-[50vh]" 처럼 높이를 준다 → 안에서 스크롤 · 머리글과 합계 줄은 고정
     - 줄의 칸은 위쪽 맞춤 · 가운데 맞춤은 <tr class="align-middle">
     - 열 구분 세로줄을 빼려면 :col-lines="false" ( 기본 = 표시 )
     - 고르기만 하는 목록은 PickTable · 화면 목록은 DataGrid
     <LineTable :columns="columns" :empty="!lines.length" empty-text="품목을 추가하세요.">
         <tr v-for="l in lines" :key="l._key"> <td class="px-1.5 py-1"><BaseInput … /></td> … </tr>
         <template #foot="{ span }"><tr><td :colspan="span - 1">합계</td><td>…</td></tr></template>
     </LineTable> -->
<template>
    <div class="border rounded overflow-auto">
        <table class="line-table w-full table-fixed" :class="[colLines ? 'line-table-cols' : '', size === 'sm' ? 'text-sm' : 'text-xs', minWidth]">
            <colgroup>
                <col v-for="c in cols" :key="c.key" :class="c.width">
            </colgroup>
            <thead class="bg-gray-50 text-gray-500 sticky top-0 z-[1] shadow-[0_1px_0_0_theme('colors.gray.200')]">
                <tr>
                    <th v-for="c in cols" :key="c.key" class="px-2 py-1.5 font-semibold" :class="ALIGN[c.align] ?? 'text-center'" :title="c.title || null">
                        <slot :name="`head-${c.key}`">{{ c.label }}</slot><span v-if="c.required" class="text-red-500"> *</span>
                        <span v-if="c.note" class="ml-1 font-normal text-gray-400">{{ c.note }}</span>
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr v-if="empty"><td :colspan="cols.length" class="px-2 py-4 text-center text-gray-400">{{ emptyText }}</td></tr>
                <slot v-else />
            </tbody>
            <tfoot v-if="$slots.foot && !empty" class="bg-gray-50 sticky bottom-0 z-[1] shadow-[0_-1px_0_0_theme('colors.gray.200')]">
                <slot name="foot" :span="cols.length" />
            </tfoot>
        </table>
    </div>
</template>

<script setup>
import { computed } from 'vue';

const props = defineProps({
    columns:   { type: Array,   required: true },
    empty:     { type: Boolean, default: false },              // 줄이 없음 → 안내 한 줄 ( 합계 줄도 숨김 )
    emptyText: { type: String,  default: '내용이 없습니다.' },
    minWidth:  { type: String,  default: '' },                 // 'min-w-[860px]' — 창이 이보다 좁으면 가로 스크롤
    colLines:  { type: Boolean, default: true },               // 열 구분 세로줄 ( false 면 뺀다 )
    size:      { type: String,  default: 'xs' },               // 글자 크기 xs( 13px ) · sm( 14px )
});
const ALIGN = { left: 'text-left', right: 'text-right', center: 'text-center' };
const cols  = computed(() => props.columns.filter(c => c.show !== false));
</script>
