<!-- 결재 진행 ( 12-21 · 전자결재 ) — 결재함 상세 · 출하 창이 같이 쓴다 ( 서버 ApprovalService::progress )
     - 이번 회차의 단계를 ▶ 로 잇는다 : 단계 이름( 결재 · 합의 · 참조 / 여러 명이면 전원 · 한 명 ) + 결재자별 상태 · 시각 · 의견
     - 지금 단계는 파란 테두리 · 반려는 빨강 · 건너뜀은 흐리게
     - 지난 회차( 재상신 전 )는 [지난 회차 n] 을 눌러 펼친다 -->
<template>
    <div class="text-xs">
        <div v-for="r in shown" :key="r.round" class="mb-2 last:mb-0">
            <p v-if="doc.rounds.length > 1" class="mb-1 text-[11px] text-gray-400">{{ r.round }}회차<template v-if="r.round === doc.round"> ( 이번 )</template></p>
            <div class="flex flex-wrap items-stretch gap-1">
                <template v-for="(st, i) in r.stages" :key="st.seq">
                    <span v-if="i" class="self-center text-gray-300">▶</span>
                    <div class="min-w-[8rem] max-w-[16rem] px-2 py-1 rounded border" :class="stageClass(st)">
                        <p class="text-[11px] mb-0.5" :class="st.current ? 'text-blue-700 font-semibold' : 'text-gray-500'">
                            {{ st.seq }}. {{ st.step_name }}<template v-if="st.members.length > 1"> · {{ st.parallel_rule === 'ANY' ? '한 명' : '전원' }}</template>
                            <template v-if="st.current"> · 진행 중</template>
                        </p>
                        <div v-for="m in st.members" :key="m.account_idx" class="leading-5">
                            <span class="font-medium" :class="m.status === 'SKIPPED' ? 'text-gray-400' : 'text-gray-800'">{{ m.name }}</span>
                            <span class="ml-1" :class="ACT_CLASS[m.status]">{{ m.is_final ? '전결' : m.status_name }}</span>
                            <span v-if="m.acted_at" class="ml-1 text-gray-400 tabular-nums">{{ m.acted_at.slice(5) }}</span>
                            <p v-if="m.comment" class="text-[11px] whitespace-pre-line break-words" :class="m.status === 'REJECTED' ? 'text-red-600' : 'text-gray-500'">“{{ m.comment }}”</p>
                        </div>
                    </div>
                </template>
            </div>
        </div>
        <button v-if="past.length" type="button" class="text-[11px] text-blue-600 hover:underline" @click="showPast = !showPast">
            {{ showPast ? '지난 회차 접기' : `지난 회차 ${past.length}` }}
        </button>
    </div>
</template>

<script setup>
import { ref, computed } from 'vue';

const props = defineProps({
    doc: { type: Object, required: true },   // ApprovalService::progress
});

const showPast = ref(false);
const current  = computed(() => props.doc.rounds.filter(r => r.round === props.doc.round));
const past     = computed(() => props.doc.rounds.filter(r => r.round !== props.doc.round).reverse());
const shown    = computed(() => showPast.value ? [...current.value, ...past.value] : current.value);

const ACT_CLASS = {
    WAITING: 'text-gray-400', APPROVED: 'text-green-700 font-semibold', AGREED: 'text-green-700 font-semibold',
    REJECTED: 'text-red-600 font-semibold', SKIPPED: 'text-gray-400', NOTIFIED: 'text-sky-600',
};
function stageClass(st) {
    if (st.current) return 'border-blue-500 bg-blue-50';
    if (st.status === 'REJECTED') return 'border-red-200 bg-red-50/60';
    if (st.status === 'DONE') return 'border-green-200 bg-green-50/50';
    if (st.status === 'SKIPPED') return 'border-gray-200 bg-gray-50 opacity-70';
    return 'border-gray-200 bg-white';
}
</script>
