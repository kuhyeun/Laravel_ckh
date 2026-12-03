<!-- 지난 긴급 공지 ( 12-03 · 공지사항 화면 [지난 긴급 공지 n건] ) — 작은 목록 창 · 서버 config.notice.urgentHistory
     - 칸 : 띄운 일시 · 내용 · 띄운 시간 · 띄운 사람 ( 지금 띄우는 중이면 빨간 표시 )
     - 10건씩 · [‹ 이전] n / m [다음 ›] ( LOT 입출고이력과 같은 모양 )
     - 찾기 : 내용으로만 ( 띄어 쓴 낱말이 모두 들어간 것 ) — Enter 또는 [찾기] · 비우면 전체
     - 정렬 : 띄운 일시 [최신순 ↓ / 오래된순 ↑] ( LOT 입출고이력 · 수주이력과 같은 단추 ) — 바꾸면 첫 페이지부터
     - 줄을 누르면 그 내용을 공지 입력 칸에 다시 채운다 ( onReuse — 같은 공지를 또 띄울 때 · 쓰기 권한 ) -->
<template>
    <div class="mt-3 text-sm flex flex-col min-h-0">
        <div class="flex items-center gap-2 pb-2">
            <BaseInput v-model="keyword" size="sm" class="w-64" placeholder="검색어를 입력하세요" title="공지 내용으로 찾습니다 ( 띄어 쓴 낱말이 모두 들어간 것 )" @keyup.enter="go(1)" />
            <BaseButton size="sm" variant="secondary" :disabled="loading" @click="go(1)">찾기</BaseButton>
            <div class="flex-1"></div>
            <button type="button" class="shrink-0 inline-flex items-center gap-1 h-[26px] px-2 rounded border border-gray-300 bg-white text-xs text-gray-600 hover:border-blue-400 hover:text-blue-700 disabled:opacity-50"
                :disabled="loading" :title="dir === 'desc' ? '누르면 오래된 것부터' : '누르면 최신 것부터'" @click="toggleDir">
                띄운 일시 <b class="text-gray-800">{{ dir === 'desc' ? '최신순 ↓' : '오래된순 ↑' }}</b>
            </button>
        </div>

        <div class="border rounded overflow-auto">
            <table class="w-full table-fixed text-xs">
                <colgroup><col class="w-36"><col><col class="w-20"><col class="w-28"></colgroup>
                <thead class="bg-gray-50 text-gray-500">
                    <tr><th class="px-2 py-1.5 text-left">띄운 일시</th><th class="px-2 py-1.5 text-left">내용</th><th class="px-2 py-1.5 text-right">띄운 시간</th><th class="px-2 py-1.5 text-left">띄운 사람</th></tr>
                </thead>
                <tbody>
                    <tr v-if="loading && !rows.length"><td colspan="4" class="px-2 py-6 text-center text-gray-400">불러오는 중…</td></tr>
                    <tr v-else-if="error"><td colspan="4" class="px-2 py-6 text-center text-red-500">{{ error }}</td></tr>
                    <tr v-else-if="!rows.length"><td colspan="4" class="px-2 py-6 text-center text-gray-400">{{ searched ? '찾는 내용의 긴급 공지가 없습니다.' : '띄운 긴급 공지가 없습니다.' }}</td></tr>
                    <tr v-for="r in rows" v-else :key="r.notice_idx" class="border-t" :class="[onReuse ? 'cursor-pointer hover:bg-blue-50' : '', loading ? 'opacity-50' : '']"
                        :title="onReuse ? '누르면 이 내용을 입력 칸에 채웁니다' : ''" @click="reuse(r)">
                        <td class="px-2 py-1.5 tabular-nums text-gray-600 whitespace-nowrap">
                            <span v-if="r.live" class="mr-1 px-1 rounded bg-red-50 text-red-600 font-semibold">띄우는 중</span>{{ r.start }}
                        </td>
                        <td class="px-2 py-1.5 truncate" :title="r.content">{{ r.content }}</td>
                        <td class="px-2 py-1.5 text-right tabular-nums text-gray-600" :title="r.end ? `~ ${r.end}` : ''">{{ minutesText(r.minutes) }}</td>
                        <td class="px-2 py-1.5 truncate text-gray-600">{{ r.user_name || '-' }}</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="!error" class="flex items-center gap-2 mt-1.5 text-xs text-gray-500">
            <span>총 <b class="text-gray-700">{{ paging.total }}</b> 건{{ onReuse ? ' · 줄을 누르면 그 내용을 다시 띄울 수 있게 채웁니다' : '' }}</span>
            <div class="flex-1"></div>
            <template v-if="paging.last > 1">
                <button type="button" class="px-2 py-0.5 rounded border hover:bg-gray-50 disabled:opacity-40 disabled:hover:bg-transparent" :disabled="loading || paging.page <= 1" @click="go(paging.page - 1)">‹ 이전</button>
                <span class="whitespace-nowrap">{{ paging.page }} / {{ paging.last }}</span>
                <button type="button" class="px-2 py-0.5 rounded border hover:bg-gray-50 disabled:opacity-40 disabled:hover:bg-transparent" :disabled="loading || paging.page >= paging.last" @click="go(paging.page + 1)">다음 ›</button>
            </template>
        </div>

        <ModalFooter>
            <BaseButton variant="secondary" size="sm" @click="$emit('close')">닫기</BaseButton>
        </ModalFooter>
    </div>
</template>

<script setup>
import { ref, reactive, onMounted } from 'vue';
import { route } from 'ziggy-js';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import ModalFooter from '@core/Components/Common/ModalFooter.vue';
import { failMsg } from '@core/Composables/useToast';

const props = defineProps({
    onReuse: { type: Function, default: null },   // ( 내용 ) → 공지 입력 칸에 채운다 ( 쓰기 권한일 때만 넘긴다 )
});
const emit = defineEmits(['close']);

const rows     = ref([]);
const loading  = ref(true);
const error    = ref('');
const keyword  = ref('');
const searched = ref('');      // 지금 목록을 찾은 검색어 ( 빈 목록 안내 글 )
const dir      = ref('desc');  // 기본 최신순
const paging   = reactive({ page: 1, total: 0, last: 1 });

const minutesText = (m) => m === null || m === undefined ? '-' : m >= 60 ? `${Math.floor(m / 60)}시간${m % 60 ? ` ${m % 60}분` : ''}` : `${m}분`;

let seq = 0;
async function go(page) {
    const my = ++seq;
    loading.value = true; error.value = '';
    const kw = keyword.value.trim();
    try {
        const { data } = await window.axios.get(route('config.notice.urgentHistory'), { params: { page, dir: dir.value, keyword: kw || undefined } });
        if (my !== seq) return;   // 그 사이 다시 찾았다
        rows.value   = data.rows ?? [];
        paging.page  = data.pagination?.page ?? 1;
        paging.total = data.pagination?.total ?? 0;
        paging.last  = data.pagination?.last_page ?? 1;
        searched.value = kw;
    } catch (e) {
        if (my === seq) error.value = failMsg(e, '지난 긴급 공지를 불러오지 못했습니다.');
    } finally {
        if (my === seq) loading.value = false;
    }
}
function toggleDir() { dir.value = dir.value === 'desc' ? 'asc' : 'desc'; go(1); }

function reuse(r) {
    if (!props.onReuse) return;
    props.onReuse(r.content);
    emit('close');
}

onMounted(() => go(1));
</script>
