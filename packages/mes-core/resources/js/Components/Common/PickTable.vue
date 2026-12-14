<!-- 고르는 얇은 표 ( 12-11 · 공통 부품 ) — 모달 · 패널 안에서 줄을 눌러 / 체크해서 고르는 짧은 목록 ( style-guide.md §5-1 · 01-공통컴포넌트.md )
     - 칸은 columns 로만 : { key, label, width( 'w-24' · 없으면 남는 폭 ), align( left · center · right ), title( 머리 설명 ),
                            format( row → 글 ), cellClass( 글 또는 row → 클래스 ), tip( row → 마우스 설명 · 기본 = 보이는 글 ), wrap( 줄바꿈 허용 ), show( false 면 숨김 ) }
       특별한 칸은 슬롯 #cell-{key}="{ row, index }" ( 배지 · 버튼 · 입력 )
     - 고르기 : 줄 누르기 = row-click · 더블클릭 = row-dblclick / selectable 이면 왼쪽 체크( v-model:selected = 키 배열 · 고를 수 없는 줄은 체크박스를 그리지 않는다 ( showLocked 면 골라진 줄만 잠긴 체크 ) · 줄 누르기도 체크 )
       activeKey = 지금 고른 줄 강조 · rowDisabled( row ) = 흐리게 · 누를 수 없음
     - 큰 창 고르기 ( 12-11 · 체크 대신 ) : 줄 누르기 → 화면이 오른쪽 PickedList 에 담고 picked( 키 )를 넘긴다 → 그 줄은 옅은 주황 · 「선택함」 · 다시 누르면 unpick( row ) ( 12-14 — 화면이 오른쪽 목록에서 뺀다 )
     - [더 불러오기] : hasMore 면 맨 아래 줄 — 누르면 load-more ( 화면이 다음 묶음을 받아 rows 에 이어 붙인다 · total 이 있으면 「10 / 37」 )
     - 스크롤 · 높이 · 테두리는 감싸는 쪽이 정한다 ( 머리줄은 sticky ) -->
<template>
    <table class="w-full table-fixed text-xs" :class="minWidth">
        <colgroup>
            <col v-if="selectable" class="w-8">
            <col v-for="c in cols" :key="c.key" :class="c.width">
        </colgroup>
        <thead class="text-gray-400 sticky top-0 bg-white z-[1] shadow-[inset_0_-1px_0_#e5e7eb]">
            <tr>
                <th v-if="selectable" class="px-1 py-1.5 text-center font-normal">
                    <input v-if="selectableRows.length" type="checkbox" class="row-check" :checked="allChecked" @change="toggleAll($event.target.checked)">
                </th>
                <th v-for="c in cols" :key="c.key" class="px-2 py-1.5 font-normal truncate" :class="alignOf(c)" :title="c.title || null">{{ c.label }}</th>
            </tr>
        </thead>
        <tbody>
            <tr v-if="loading && !rows.length"><td :colspan="span" class="px-2 py-3 text-center text-gray-400">{{ loadingText }}</td></tr>
            <tr v-else-if="!rows.length"><td :colspan="span" class="px-2 py-3 text-center text-gray-400"><slot name="empty">{{ emptyText }}</slot></td></tr>
            <tr v-for="(r, i) in rows" v-else :key="keyOf(r, i)" class="border-t border-gray-100" :class="rowClasses(r)"
                @click="onClick(r)" @dblclick="onDblClick(r)">
                <td v-if="selectable" class="px-1 py-1 text-center" @click.stop>
                    <input v-if="canSelectRow(r)" type="checkbox" class="row-check" :checked="isChecked(r)" @change="toggle(r)">
                    <input v-else-if="showLocked && isChecked(r)" type="checkbox" class="row-check" checked disabled>
                </td>
                <td v-for="(c, ci) in cols" :key="c.key" class="px-2 py-1" :class="[alignOf(c), c.wrap ? 'break-words' : 'truncate', cellClassOf(c, r)]" :title="c.wrap ? null : tipOf(c, r)">
                    <slot :name="`cell-${c.key}`" :row="r" :index="i">{{ textOf(c, r) }}</slot>
                    <span v-if="ci === 0 && isPicked(r)" class="ml-1 inline-block align-top leading-4 text-[10px] px-1 rounded bg-amber-100 text-amber-700">{{ pickedLabel }}</span>
                </td>
            </tr>
            <tr v-if="hasMore && rows.length">
                <td :colspan="span" class="p-0 border-t border-gray-100">
                    <button type="button" class="w-full py-1.5 text-center text-blue-700 hover:bg-blue-50 disabled:text-gray-400" :disabled="loadingMore" @click="emit('load-more')">
                        {{ loadingMore ? '불러오는 중...' : `더 불러오기 ${total != null ? `( ${rows.length} / ${total} )` : ''}` }}
                    </button>
                </td>
            </tr>
        </tbody>
    </table>
</template>

<script setup>
import { computed } from 'vue';

const props = defineProps({
    columns:     { type: Array,  required: true },
    rows:        { type: Array,  default: () => [] },
    rowKey:      { type: [String, Function], default: null },   // 키 칸 이름 또는 row → 키 ( 없으면 순번 )
    loading:     { type: Boolean, default: false },
    loadingText: { type: String,  default: '불러오는 중...' },
    emptyText:   { type: String,  default: '목록이 없습니다.' },
    minWidth:    { type: String,  default: '' },                // 표 최소 폭 'min-w-[900px]' ( 감싼 div 는 overflow-x-auto )
    clickable:   { type: Boolean, default: true },              // 줄에 손 모양 · 강조
    activeKey:   { type: [String, Number], default: null },     // 지금 고른 줄
    rowDisabled: { type: Function, default: null },             // row → true 면 흐리게 · 누를 수 없음
    rowClass:    { type: Function, default: null },             // row → 클래스 ( 더할 것 )
    selectable:  { type: Boolean, default: false },             // 왼쪽 체크
    selected:    { type: Array,   default: () => [] },          // v-model:selected ( 키 )
    canSelect:   { type: Function, default: null },             // row → 체크할 수 있나 ( 기본 = 누를 수 있는 줄 )
    showLocked:  { type: Boolean, default: false },             // 체크할 수 없지만 골라진 줄 = 잠긴 체크 표시 ( 잠금 모드에서 누가 골라졌는지 보이게 )
    picked:      { type: Array,   default: () => [] },          // 오른쪽 「선택한 것」( PickedList )에 담긴 키 — 옅은 주황 · 「선택함」 · 다시 누르면 unpick
    pickedLabel: { type: String,  default: '선택함' },
    hasMore:     { type: Boolean, default: false },             // [더 불러오기]
    loadingMore: { type: Boolean, default: false },
    total:       { type: Number,  default: null },
});
const emit = defineEmits(['row-click', 'row-dblclick', 'update:selected', 'load-more', 'unpick']);

const cols = computed(() => props.columns.filter(c => c.show !== false));
const span = computed(() => cols.value.length + (props.selectable ? 1 : 0));

const keyOf = (r, i) => props.rowKey ? (typeof props.rowKey === 'function' ? props.rowKey(r) : r[props.rowKey]) : i;
const rowKeyOf = (r) => keyOf(r, props.rows.indexOf(r));
const isPicked = (r) => props.picked.length > 0 && props.picked.includes(rowKeyOf(r));
const disabled = (r) => isPicked(r) || !!props.rowDisabled?.(r);
const canSelectRow = (r) => props.canSelect ? props.canSelect(r) : !disabled(r);

const alignOf = (c) => c.align === 'right' ? 'text-right' : c.align === 'center' ? 'text-center' : 'text-left';
const textOf = (c, r) => c.format ? c.format(r) : (r[c.key] ?? '');
const tipOf = (c, r) => { const t = c.tip ? c.tip(r) : textOf(c, r); return t === '' || t == null ? null : String(t); };
const cellClassOf = (c, r) => typeof c.cellClass === 'function' ? c.cellClass(r) : (c.cellClass ?? '');

const isChecked = (r) => props.selected.includes(rowKeyOf(r));
const selectableRows = computed(() => props.selectable ? props.rows.filter(canSelectRow) : []);
const allChecked = computed(() => selectableRows.value.length > 0 && selectableRows.value.every(isChecked));

function toggle(r) {
    const k = rowKeyOf(r);
    emit('update:selected', props.selected.includes(k) ? props.selected.filter(x => x !== k) : [...props.selected, k]);
}
function toggleAll(on) {
    const keys = selectableRows.value.map(rowKeyOf);
    emit('update:selected', on ? [...new Set([...props.selected, ...keys])] : props.selected.filter(k => !keys.includes(k)));
}
function onClick(r) {
    if (isPicked(r)) { emit('unpick', r); return; }   // 담은 줄을 다시 누르면 빼기 ( 12-14 — 오른쪽 ✕ 대신 )
    if (disabled(r)) return;
    if (props.selectable && canSelectRow(r)) toggle(r);
    emit('row-click', r);
}
function onDblClick(r) {
    if (!disabled(r)) emit('row-dblclick', r);
}
function rowClasses(r) {
    const off = disabled(r);
    const active = props.activeKey != null && rowKeyOf(r) === props.activeKey;
    if (isPicked(r)) return ['bg-amber-50/70', 'cursor-pointer hover:bg-amber-100', props.rowClass?.(r) ?? ''];
    return [
        off ? 'text-gray-400' : (props.clickable ? 'cursor-pointer' : ''),
        active ? 'bg-blue-100' : (!off && props.clickable ? 'hover:bg-blue-50' : ''),
        props.rowClass?.(r) ?? '',
    ];
}
</script>
