<!-- 현물 재고 표 ( 12-11 ) — 현물수정 등록 창 위 · 큰 창( RepairStockBoardModal ) 이 같이 쓴다 · 표 = PickTable
     - 계산( 추가됨 · 이번 건 · 남음 · 고를 수 있나 )은 등록 창이 함수로 넘긴다 ( 창의 줄 수량을 바로 따라간다 )
     - 줄 누르기 = 바로 줄에 넣기 ( 12-11 · 체크 없음 — 넣은 줄 · 미사용 품목은 흐리게 · 누를 수 없음 → 두 번 들어가지 않는다 ) · 최근 입고 순 10 개씩 [더 불러오기] -->
<template>
    <PickTable :columns="COLUMNS" :rows="rows" row-key="repair_item_idx" min-width="min-w-[1000px]"
        :row-disabled="r => !calc.canPick(r)" :row-class="rowClass" :picked="picked"
        :loading="loading" :empty-text="emptyText" :has-more="hasMore" :loading-more="loadingMore" :total="total"
        @row-click="r => emit('add', [r])" @unpick="r => emit('remove', r)" @load-more="emit('load-more')">
        <template #cell-item="{ row: r }">
            <span class="font-medium">{{ r.item_code }}</span> {{ withSpec(r.item_name, r.item_spec) }}
            <span v-if="calc.isAdded(r)" class="ml-1 inline-block align-top leading-4 text-[10px] px-1 rounded bg-blue-100 text-blue-700">추가됨</span>
            <span v-else-if="!r.item_in_use" class="ml-1 inline-block align-top leading-4 text-[10px] px-1 rounded bg-gray-100 text-gray-500">미사용 품목</span>
        </template>
    </PickTable>
</template>

<script setup>
import PickTable from '@core/Components/Common/PickTable.vue';
import { fmtNum, fmtQty, withSpec } from '@core/Utils/format';

const props = defineProps({
    rows:        { type: Array,   default: () => [] },
    calc:        { type: Object,  required: true },               // { isAdded, thisNeed, leftOf, canPick } ( 등록 창 )
    loading:     { type: Boolean, default: false },
    emptyText:   { type: String,  default: '재고가 있는 현물이 없습니다.' },
    hasMore:     { type: Boolean, default: false },
    loadingMore: { type: Boolean, default: false },
    total:       { type: Number,  default: null },
    picked:      { type: Array,   default: () => [] },            // 큰 창 오른쪽 「선택한 것」 ( repair_item_idx · PickTable 이 「선택함」 · 다시 누르면 remove ( 12-14 ) )
});
const emit = defineEmits(['add', 'remove', 'load-more']);   // remove = 담은 줄을 다시 누름 ( 12-14 · 큰 창 )

const partnerNames = (r) => r.partners.map(p => p.partner_name).join(', ');
const COLUMNS = [
    { key: 'repair_code', label: '현물품' },
    { key: 'item', label: '원래 품목 ( 수정해서 나갈 품목 )', tip: r => withSpec(`${r.item_code} ${r.item_name}`, r.item_spec) },
    { key: 'qty', label: '재고', width: 'w-24', align: 'right', format: r => fmtQty(r.qty, r.spec_unit) },
    { key: 'reserved', label: '접수 중', width: 'w-24', align: 'right', title: '다른 열린 현물수정에 잡힌 수량 ( 이미 자재출고한 만큼은 뺌 )',
      format: r => fmtNum(r.reserved), cellClass: r => r.reserved > 0 ? 'text-amber-700' : 'text-gray-400' },
    { key: 'this', label: '이번 건', width: 'w-24', align: 'right', title: '이 현물수정 줄에 넣은 수량 ( 이미 자재출고한 만큼은 뺌 )',
      format: r => fmtNum(props.calc.thisNeed(r)), cellClass: r => props.calc.thisNeed(r) > 0 ? 'text-blue-700' : 'text-gray-400' },
    { key: 'left', label: '남음', width: 'w-24', align: 'right',
      format: r => fmtNum(props.calc.leftOf(r)), cellClass: r => props.calc.leftOf(r) < 0 ? 'font-semibold text-red-500' : 'font-semibold' },
    { key: 'partners', label: '들어온 고객사', width: 'w-40', format: r => partnerNames(r) || '—', cellClass: 'text-gray-500' },
    { key: 'last_in_at', label: '최근 입고', width: 'w-24', align: 'center', cellClass: 'text-gray-500' },
];
// 넣은 줄은 옅은 파랑 ( 손 모양 없음 · 누를 수 없음은 rowDisabled 가 ) · 남음 0 이하는 흐리게
const rowClass = (r) => props.calc.isAdded(r) ? 'bg-blue-50/60 !text-gray-700' : (props.calc.leftOf(r) <= 0 ? 'text-gray-400' : '');
</script>
