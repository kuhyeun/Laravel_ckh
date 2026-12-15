<!-- 생산계획 → 작업지시 : 따로 / 묶어서 고르기 ( 12-15 ) — 생산계획관리 [작업지시] 에서 계획을 2건 이상 골랐을 때
     - 계획마다 따로 : 지시서 N건 — 계획마다 작업지시서 창을 차례로 연다 ( 착수 · 기한 = 그 계획의 시작 · 완료 예정일 )
     - 하나로 묶기   : 지시서 1건 — 계획마다 줄 하나 · 착수 = 가장 이른 시작 · 기한 = 가장 늦은 완료 ( 전과 같음 )
     - 처음 고른 값 : 날짜가 서로 다르면 따로 · 모두 같으면 묶기
     - [다음] → onNext( 'split' | 'merge' ) 뒤 닫는다 -->
<template>
    <div class="mt-3 text-[13px] flex flex-col gap-3">
        <label class="flex flex-col gap-1.5 px-3 py-2 rounded border cursor-pointer" :class="mode === 'split' ? 'border-blue-400 bg-blue-50/50' : 'border-gray-200'">
            <span class="flex items-center gap-2">
                <input v-model="mode" type="radio" value="split" />
                <b>계획마다 따로</b>
                <span class="text-gray-500">작업지시서 {{ plans.length }}건</span>
            </span>
            <div class="ml-5 border rounded bg-white max-h-56 overflow-auto">
                <table class="w-full table-fixed text-xs">
                    <colgroup><col class="w-28"><col><col class="w-24"><col class="w-44"></colgroup>
                    <tbody>
                        <tr v-for="p in sorted" :key="p.production_plan_idx" class="border-t first:border-t-0">
                            <td class="px-2 py-1 text-gray-600">{{ p.plan_no }}</td>
                            <td class="px-2 py-1 truncate" :title="`${p.item_code} ${p.item_name}`">{{ p.item_code }} {{ p.item_name }}</td>
                            <td class="px-2 py-1 text-right">{{ fmtNum(p.remain_qty) }} {{ p.spec_unit || '' }}</td>
                            <td class="px-2 py-1 text-center text-gray-600">{{ p.start_date }} ~ {{ p.end_date }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <span v-if="mode === 'split'" class="ml-5 text-xs text-gray-400">작업지시서 창이 계획마다 차례로 열립니다. 저장하면 다음 계획 창이 열립니다.</span>
        </label>

        <label class="flex items-center gap-2 px-3 py-2 rounded border cursor-pointer" :class="mode === 'merge' ? 'border-blue-400 bg-blue-50/50' : 'border-gray-200'">
            <input v-model="mode" type="radio" value="merge" />
            <b>하나로 묶기</b>
            <span class="text-gray-500">작업지시서 1건 · {{ mergedStart }} ~ {{ mergedEnd }}</span>
        </label>

        <ModalFooter>
            <BaseButton variant="secondary" size="sm" @click="emit('close')">취소</BaseButton>
            <BaseButton variant="primary" size="sm" @click="next">다음</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, computed } from 'vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import { fmtNum } from '@core/Utils/format';

const props = defineProps({
    plans:  { type: Array,    required: true },   // 고른 계획 ( 작업지시 가능한 것 )
    onNext: { type: Function, required: true },   // ( 'split' | 'merge' )
});
const emit = defineEmits(['close']);

const sorted      = computed(() => [...props.plans].sort((a, b) => (a.start_date + a.plan_no).localeCompare(b.start_date + b.plan_no)));
const mergedStart = computed(() => props.plans.map(p => p.start_date).sort()[0]);
const mergedEnd   = computed(() => props.plans.map(p => p.end_date).sort().at(-1));
const sameDates   = props.plans.every(p => p.start_date === props.plans[0].start_date && p.end_date === props.plans[0].end_date);
const mode        = ref(sameDates ? 'merge' : 'split');

function next() {
    const m = mode.value;
    emit('close');
    props.onNext(m);
}
</script>
