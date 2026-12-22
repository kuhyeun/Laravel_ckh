<!-- 활동 로그 백업 파일 ( 12-22 · 설정 > 활동 로그 [백업 파일] )
     - 보관 기간( 시스템 설정 「활동 로그」 )이 지난 기록을 매일 새벽 달별 파일로 옮긴다 ( mes:prune · ActivityArchiveService )
     - 줄 = 한 달 · [내려받기] = 서버가 압축을 풀어 CSV 로 ( 엑셀로 바로 열림 ) -->
<template>
    <div class="mt-3 text-sm flex flex-col min-h-0">
        <p class="text-xs text-gray-500 mb-2">
            보관 : 화면 열기 <b class="text-gray-700">{{ days(keep.view_days) }}</b> · 그 밖의 기록 <b class="text-gray-700">{{ days(keep.keep_days) }}</b>
            · 매일 새벽 3시 30분에 지난 기록을 {{ keep.archive ? '이 파일로 옮기고' : '백업 없이' }} 지웁니다
        </p>
        <div class="border rounded overflow-auto max-h-[50vh]">
            <table class="w-full text-[13px]">
                <thead class="bg-gray-50 text-gray-500 sticky top-0">
                    <tr>
                        <th class="px-3 py-1.5 text-left font-medium">달</th>
                        <th class="px-3 py-1.5 text-right font-medium w-28">크기 ( 압축 )</th>
                        <th class="px-3 py-1.5 text-center font-medium w-36">마지막 추가</th>
                        <th class="px-3 py-1.5 w-28"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="loading"><td colspan="4" class="px-3 py-6 text-center text-gray-400">불러오는 중…</td></tr>
                    <tr v-else-if="!files.length"><td colspan="4" class="px-3 py-6 text-center text-gray-400">아직 백업 파일이 없습니다.</td></tr>
                    <tr v-for="f in files" :key="f.name" class="border-t">
                        <td class="px-3 py-1.5 font-medium text-gray-700">{{ f.month.replace('-', '년 ') }}월</td>
                        <td class="px-3 py-1.5 text-right tabular-nums text-gray-600">{{ size(f.size) }}</td>
                        <td class="px-3 py-1.5 text-center tabular-nums text-gray-500">{{ f.updated_at }}</td>
                        <td class="px-3 py-1.5 text-center">
                            <a :href="route('basic.activity.archives.download', f.name)" class="inline-flex items-center gap-1 text-blue-600 hover:underline">
                                <ArrowDownTrayIcon class="w-4 h-4" />내려받기
                            </a>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p class="text-[11px] text-gray-400 mt-1.5">내려받으면 CSV 파일입니다. 한 달 안에서는 오래된 순이고, 첫 열 IDX 가 같은 줄은 같은 기록입니다.</p>

        <div class="modal-foot flex items-center justify-end gap-2 mt-3 pt-4 border-t">
            <BaseButton size="sm" variant="secondary" @click="emit('close')">닫기</BaseButton>
        </div>
    </div>
</template>

<script setup>
import { ref, onMounted } from 'vue';
import { route } from 'ziggy-js';
import { ArrowDownTrayIcon } from '@heroicons/vue/24/outline';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import { useToast } from '@core/Composables/useToast';

const props = defineProps({
    keep: { type: Object, default: () => ({}) },
});
const emit = defineEmits(['close']);
const { showFlash } = useToast();

const files   = ref([]);
const keep    = ref({ ...props.keep });
const loading = ref(true);

const days = (n) => n ? `${n}일` : '계속 둠';
const size = (b) => b >= 1048576 ? `${(b / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(b / 1024))} KB`;

onMounted(async () => {
    try {
        const { data } = await window.axios.get(route('basic.activity.archives'));
        files.value = data.files ?? [];
        keep.value  = data.keep ?? keep.value;
    } catch (e) {
        showFlash('백업 파일 목록을 불러오지 못했습니다.', true);
    } finally {
        loading.value = false;
    }
});
</script>
