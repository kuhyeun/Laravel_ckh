<!-- 작업지시 날짜 변경 이력 ( 11-27 ) — 착수 예정일 · 생산 기한이 바뀐 기록 ( 최신순 · production.workOrder.dateLogs )
     - 작업지시 창의 「변경 이력 N」 · 목록 생산 기한 칸의 「변경 N」 에서 연다
     - 차이 = 바꾼 뒤 − 바꾸기 전 ( 늦춤 + 빨강 · 당김 − 파랑 ) -->
<template>
    <div class="mt-3 text-sm">
        <p v-if="loading" class="py-8 text-center text-gray-400">불러오는 중…</p>
        <p v-else-if="error" class="py-8 text-center text-red-500">{{ error }}</p>
        <p v-else-if="!rows.length" class="py-8 text-center text-gray-400">날짜를 바꾼 기록이 없습니다.</p>
        <div v-else class="border border-gray-200 rounded overflow-hidden">
            <table class="line-table-cols w-full text-sm">
                <thead class="bg-gray-50 text-gray-500 text-xs">
                    <tr>
                        <th class="px-3 py-2 text-left font-semibold">바꾼 일시</th>
                        <th class="px-3 py-2 text-left font-semibold">항목</th>
                        <th class="px-3 py-2 text-center font-semibold">바꾸기 전</th>
                        <th class="px-1 py-2"></th>
                        <th class="px-3 py-2 text-center font-semibold">바꾼 뒤</th>
                        <th class="px-3 py-2 text-right font-semibold">차이</th>
                        <th class="px-3 py-2 text-left font-semibold">바꾼 사람</th>
                        <th class="px-3 py-2 text-left font-semibold">바꾼 곳</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(r, i) in rows" :key="i" class="border-t border-gray-100">
                        <td class="px-3 py-1.5 tabular-nums text-gray-600 whitespace-nowrap">{{ r.changed_at }}</td>
                        <td class="px-3 py-1.5 whitespace-nowrap" :class="r.field === 'DUE' ? 'font-semibold text-gray-800' : 'text-gray-700'">{{ r.field_label }}</td>
                        <td class="px-3 py-1.5 text-center tabular-nums text-gray-400 line-through">{{ r.before_date ?? '-' }}</td>
                        <td class="px-1 py-1.5 text-gray-300">→</td>
                        <td class="px-3 py-1.5 text-center tabular-nums font-semibold text-gray-800">{{ r.after_date ?? '-' }}</td>
                        <td class="px-3 py-1.5 text-right tabular-nums font-semibold whitespace-nowrap" :class="r.days > 0 ? 'text-red-600' : r.days < 0 ? 'text-blue-600' : 'text-gray-400'">
                            {{ r.days === null ? '' : r.days > 0 ? `+${r.days}일` : `${r.days}일` }}
                        </td>
                        <td class="px-3 py-1.5 whitespace-nowrap">{{ r.changed_by ?? '-' }}</td>
                        <td class="px-3 py-1.5 text-xs text-gray-500 whitespace-nowrap">{{ r.via_label }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p class="mt-2 text-[11px] text-gray-400">차이 : 늦춤은 + ( 빨강 ) · 당김은 − ( 파랑 ) · 지시서를 처음 등록할 때의 날짜는 기록하지 않습니다.</p>

        <ModalFooter>
            <BaseButton size="sm" variant="secondary" @click="emit('close')">닫기</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';

const props = defineProps({
    sheetIdx: { type: Number, required: true },
});
const emit = defineEmits(['close']);

const rows    = ref([]);
const loading = ref(true);
const error   = ref('');

onMounted(async () => {
    try {
        const { data } = await window.axios.get(route('production.workOrder.dateLogs', props.sheetIdx), { params: { _t: Date.now() } });
        rows.value = data.rows ?? [];
    } catch (e) {
        error.value = e.response?.status === 403 ? '권한이 없습니다.' : '이력을 불러오지 못했습니다.';
    } finally {
        loading.value = false;
    }
});
</script>
