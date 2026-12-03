<!-- 종료할 작업 고르기 ( 12-03 · 시스템 설정 production.op_run_start_stop ) — 공정흐름표 종료 코드를 찍었는데 종료할 수 있는 진행 중 작업이 여럿일 때
     - 줄 : 설비 · 작업자 · 시작 시각 · 경과 ( 내 작업은 초록 표시 · 먼저 ) — 누르면 onPick( 작업 ) → 그 작업의 종료( 실적 등록 ) 창
     - 하나뿐이면 이 창 없이 바로 ( OpResultWoModal ) -->
<template>
    <div class="mt-3 text-sm">
        <p class="mb-2 text-xs text-gray-500">종료할 작업을 고르세요.</p>
        <div class="space-y-1.5">
            <button v-for="sx in sorted" :key="sx.session_idx" type="button"
                class="w-full text-left px-3 py-2 rounded-lg border bg-white flex items-center gap-3 hover:border-green-400 hover:bg-green-50"
                :class="sx.mine ? 'border-green-400 ring-1 ring-green-200' : 'border-gray-200'" @click="pick(sx)">
                <div class="min-w-0 flex-1">
                    <p class="flex items-center gap-1.5">
                        <span class="font-semibold text-gray-800 truncate">{{ sx.equipment_name ?? '설비 없음' }}</span>
                        <span v-if="sx.mine" class="shrink-0 px-1.5 rounded text-[11px] font-semibold bg-green-100 text-green-700">내 작업</span>
                    </p>
                    <p class="mt-2 text-xs text-gray-600 truncate"><span class="text-gray-400">작업자</span> {{ sx.operator }} · <span class="text-gray-400">시작</span> <span class="tabular-nums">{{ sx.started_at }}</span></p>
                </div>
                <div class="shrink-0 text-right">
                    <p class="text-[11px] text-gray-400">경과</p>
                    <p class="font-bold text-green-600 tabular-nums">{{ elapsed(sx.started_at) }}</p>
                </div>
            </button>
        </div>
        <ModalFooter>
            <BaseButton variant="secondary" size="sm" @click="$emit('close')">취소</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { computed } from 'vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';

const props = defineProps({
    sessions: { type: Array, required: true },   // 내 진행 중 작업 ( 내가 시작 · 작업자가 나 )
    onPick:   { type: Function, required: true },
});
const emit = defineEmits(['close']);

const sorted = computed(() => [...props.sessions].sort((a, b) => (b.mine ? 1 : 0) - (a.mine ? 1 : 0) || String(a.started_at).localeCompare(String(b.started_at))));

function elapsed(from) {
    const m = Math.max(0, Math.round((Date.now() - new Date(String(from).replace(' ', 'T')).getTime()) / 60000));
    const d = Math.floor(m / 1440), h = Math.floor((m % 1440) / 60), mm = m % 60;
    return d ? `${d}일 ${h}시간` : h ? (mm ? `${h}시간 ${mm}분` : `${h}시간`) : `${mm}분`;
}

function pick(sx) {
    emit('close');
    props.onPick(sx);
}
</script>
