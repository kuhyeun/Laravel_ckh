<!-- 날짜 · 일시 표시 + [수정] ( 공통 · 11-25 · 11-30 개편 ) — 등록한 기록의 날짜를 고친다
     11-30 : 그 자리 입력 칸 → [수정] 을 누르면 작은 창( DateEditDialog )에서 고친다 · 평소 표시는 한 줄( 줄바꿈 없음 )
     - value · mode( date | datetime ) · field( 서버로 보낼 키 ) · label · url · payload( 함께 보낼 값 ) · display( 평소 보일 글자 — 없으면 value )
     - fields : 여러 칸을 한 창에서 ( 예 : 작업 시작 · 종료 ) — [{ key, label, mode, value, required }] · 주면 value · field 대신
     - warning : 있으면 [저장] 때 확인 창 ( 재고 원장 등 날짜별 결과가 바뀌는 기록 )
     - target : 창 위 한 줄 ( 무엇을 고치는지 ) · 바뀐 게 없으면 저장하지 않고 닫는다 · 성공하면 토스트 + saved( 응답 )
     - 서버 : 라우트 이름 끝 editDate · DateEdit 규칙 ( 미래 · 소급 · 순서 검사 ) -->
<template>
    <span class="inline-flex items-center gap-1 align-middle whitespace-nowrap">
        <span :class="textClass">{{ shown }}</span>
        <button v-if="canEdit" type="button" class="shrink-0 text-[11px] text-blue-600 hover:underline" :title="`${label || '날짜'} 고치기`" @click.stop="open">수정</button>
    </span>
</template>

<script setup>
import { computed } from 'vue';
import DateEditDialog from '@core/Components/Common/DateEditDialog.vue';
import { useModalStore } from '@core/Stores/modalStore';

const props = defineProps({
    value:     { type: String,  default: '' },
    mode:      { type: String,  default: 'datetime' },   // date | datetime
    field:     { type: String,  default: '' },
    fields:    { type: Array,   default: null },         // 여러 칸 ( 11-30 ) [{ key, label, mode, value, required }]
    url:       { type: String,  required: true },
    payload:   { type: Object,  default: () => ({}) },
    label:     { type: String,  default: '' },
    target:    { type: String,  default: '' },
    warning:   { type: String,  default: '' },
    canEdit:   { type: Boolean, default: true },
    textClass: { type: String,  default: '' },
    display:   { type: String,  default: null },         // 평소 보일 글자 ( 예 : 「시작 ~ 종료」 )
    pickerClass: { type: String, default: '' },          // 11-30 : 쓰지 않음 ( 창에서 고친다 ) — 부르는 쪽 호환
});
const emit = defineEmits(['saved', 'editing']);   // editing : 11-30 부터 보내지 않음 ( 그 자리에서 고치지 않는다 )
const modalStore = useModalStore();

const shown = computed(() => props.display !== null ? props.display
    : props.mode === 'datetime' ? String(props.value ?? '').slice(0, 16) : String(props.value ?? '').slice(0, 10));

function open() {
    const fields = props.fields ?? [{ key: props.field, label: props.label || '날짜', mode: props.mode, value: props.value, required: true }];
    modalStore.open(DateEditDialog, {
        modalTitle: `${props.label || '날짜'} 수정`,
        target: props.target,
        fields,
        warning: props.warning,
        url: props.url,
        payload: props.payload,
        onDone: (data) => emit('saved', data),
    }, { size: 'sm', closeOnClickOutside: false });
}
</script>
