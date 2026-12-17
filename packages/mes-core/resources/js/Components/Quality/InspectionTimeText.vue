<!-- 저장된 검사의 시작 ~ 종료 · 걸린 시간 + [수정] ( 12-17 · 검사 결과 · 이력 공통 )
     - insp : { inspection_idx, started_at, ended_at } ( 'YYYY-MM-DD HH:mm' ) · base : 옆에 보이는 검사일시 — 같은 날이면 시각만 보인다
     - 전에 저장한 검사는 시간이 없다 → 「시간 미입력」 · [수정] 으로 넣을 수 있다
     - 재고 · 불량 일시는 바뀌지 않는다 ( 검사일시는 따로 고친다 ) -->
<template>
    <InlineDateEdit label="검사 시간" :fields="fields" :display="text" :url="route(routeName, insp.inspection_idx)" :can-edit="canEdit"
        :text-class="insp.started_at ? '' : 'text-gray-400'" @saved="emit('saved')" />
</template>

<script setup>
import { computed } from 'vue';
import { route } from 'ziggy-js';
import InlineDateEdit from '@core/Components/Common/InlineDateEdit.vue';
import { minText, minutesBetween } from '@core/Utils/format';

const props = defineProps({
    insp:      { type: Object,  required: true },
    base:      { type: String,  default: '' },
    canEdit:   { type: Boolean, default: false },
    routeName: { type: String,  default: 'quality.time.editDate' },   // 외주 = outsourcing.inspection.time.editDate
});
const emit = defineEmits(['saved']);

const fields = computed(() => [
    { key: 'started_at', label: '검사 시작일시', mode: 'datetime', value: props.insp.started_at ?? '' },
    { key: 'ended_at',   label: '검사 종료일시', mode: 'datetime', value: props.insp.ended_at ?? '' },
]);
const text = computed(() => {
    const { started_at: s, ended_at: e } = props.insp;
    if (!s || !e) return '시간 미입력';
    const base = String(props.base ?? '').slice(0, 10);
    const at = (v) => v.slice(0, 10) === base ? v.slice(11) : v.slice(5);   // 검사일시와 같은 날이면 시각만 · 다르면 월-일까지
    return `${at(s)} ~ ${at(e)} ( ${minText(minutesBetween(s, e))} )`;
});
</script>
