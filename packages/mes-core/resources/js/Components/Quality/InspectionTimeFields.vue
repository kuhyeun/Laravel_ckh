<!-- 검사 시작일시 · 종료일시 입력 ( 12-17 · 수입 · 공정 · 초중종 · 출하 · 외주 검사 창 공통 ) — 4칸 격자 안에 놓으면 한 줄을 다 쓴다
     - form : 부르는 쪽 reactive( started_at · ended_at · inspected_at ) — 값을 직접 고친다
     - 시작 = 창을 연 시각이 미리 들어 있다 · 종료 = 비어 있다( [지금] ) → 걸린 시간을 옆에 보인다
     - 종료를 넣으면 검사일시( 재고에 잡히는 시각 )도 같은 시각으로 따라간다 — 검사일시를 직접 고쳤으면 그대로 둔다 -->
<template>
    <div class="col-span-4 grid grid-cols-[repeat(3,minmax(0,1fr))_13rem] gap-x-4 gap-y-3">
        <FormField label="검사 시작일시" required :error="errors.started_at">
            <template #label-extra><button v-if="!disabled" type="button" class="text-xs text-blue-600 hover:underline" @click="setNow('started_at', $event)">지금</button></template>
            <BaseDatePicker v-model="form.started_at" mode="datetime" class="w-full" :disabled="disabled" />
        </FormField>
        <FormField label="검사 종료일시" required :error="errors.ended_at">
            <template #label-extra><button v-if="!disabled" type="button" class="text-xs text-blue-600 hover:underline" @click="setNow('ended_at', $event)">지금</button></template>
            <BaseDatePicker v-model="form.ended_at" mode="datetime" class="w-full" :disabled="disabled" />
        </FormField>
        <div class="col-span-2 self-end h-[30px] flex items-center gap-2 text-sm">
            <span class="text-gray-500">검사 시간</span>
            <span v-if="minutes === null" class="text-gray-400">—</span>
            <span v-else-if="minutes < 0" class="text-red-500">종료가 시작보다 빠릅니다</span>
            <b v-else class="tabular-nums">{{ minText(minutes) }}</b>
        </div>
    </div>
</template>

<script setup>
import { computed, watch } from 'vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import FormField from '@core/Components/Common/FormField.vue';
import { minText, minutesBetween } from '@core/Utils/format';

const props = defineProps({
    form:     { type: Object,  required: true },
    errors:   { type: Object,  default: () => ({}) },
    disabled: { type: Boolean, default: false },
});

const pad = (n) => String(n).padStart(2, '0');
function nowText() {
    const d = new Date();
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}
function setNow(key, e) {
    props.form[key] = nowText();
    e.target.dispatchEvent(new Event('change', { bubbles: true }));   // FormField 의 오류 표시를 끈다 ( 칸을 고친 것 )
}
const minutes = computed(() => minutesBetween(props.form.started_at, props.form.ended_at));

// 검사일시 따라가기 — auto = 우리가 넣은( 또는 처음 ) 검사일시. 지금 값이 그것과 다르면 사람이 고친 것
let auto = props.form.inspected_at;
watch(() => props.form.ended_at, (v) => {
    if (!v) { auto = props.form.inspected_at; return; }   // 다음 입력( 저장 뒤 다시 연 폼 )
    if (props.form.inspected_at === auto) { props.form.inspected_at = v; auto = v; }
});
</script>
