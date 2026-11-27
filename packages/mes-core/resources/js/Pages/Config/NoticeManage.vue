<!-- 공지사항 ( 1019 · 11-27 ) / 기준정보관리 > 공지사항 — 모니터링 화면 아래에 흐르는 공지
     - 공지 설정 : 흐름 시간( 한 바퀴 초 · 기본 45초 — 비우면 기본 ) + 미리보기( 오늘 게시될 공지가 실제처럼 흐른다 )
     - 공지 목록 : 순서( 끌어 옮기기 ) · 내용 · 게시 기간( 비우면 항상 ) · 사용( 끄면 숨김 ) — 모니터링에는 오늘 게시 · 사용인 것만 ◆ 로 이어 붙인다
     - [저장] 한 번에 목록 · 흐름 시간 모두 ( 목록에서 지운 공지는 저장할 때 삭제 — 삭제 권한 )
     - 모니터링 화면은 5분마다 다시 불러온다 ( MonitorLayout ) -->
<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">
        <div class="flex items-center gap-2 pb-2 shrink-0">
            <span class="text-xs text-gray-400">모니터링 화면 아래에 흐르는 공지입니다. 켜 둔 모니터에는 5분 안에 반영됩니다.</span>
            <div class="flex-1"></div>
            <span v-if="dirty" class="text-xs text-amber-600">저장하지 않은 변경이 있습니다</span>
            <BaseButton v-if="canWrite" variant="primary" :disabled="saving || !dirty" @click="save">저장</BaseButton>
        </div>

        <p v-if="loading" class="py-10 text-center text-gray-400">불러오는 중…</p>

        <div v-else class="flex-1 min-h-0 overflow-y-auto space-y-4 pb-4">
            <!-- 공지 설정 -->
            <section class="border border-gray-200 rounded">
                <div class="px-4 py-2 bg-gray-50/70 border-b border-gray-200">
                    <span class="text-sm font-semibold text-gray-700">공지 설정</span>
                </div>
                <div class="p-4 space-y-3">
                    <div class="flex items-center gap-3">
                        <label for="notice-sec" class="w-28 shrink-0 text-sm text-gray-600 font-semibold">흐름 시간</label>
                        <BaseInput id="notice-sec" v-model="noticeSec" type="number" class="w-28" :placeholder="`기본 ${NOTICE_DEFAULT_SEC}`" :disabled="!canWrite" />
                        <span class="text-sm text-gray-500">초 · 한 바퀴 흐르는 시간 ( {{ MIN_SEC }} ~ {{ MAX_SEC }}초 · 기본 {{ NOTICE_DEFAULT_SEC }}초 — 비우면 기본 )</span>
                    </div>
                    <p v-if="errors.notice_sec" class="err pl-[7.75rem]">{{ errors.notice_sec[0] }}</p>
                    <div class="flex items-center gap-3">
                        <span class="w-28 shrink-0 text-sm text-gray-600 font-semibold">미리보기</span>
                        <div class="flex-1 min-w-0 flex items-center gap-3 px-3 py-2 rounded border border-amber-200 bg-amber-50/40">
                            <span class="shrink-0 text-xs font-bold tracking-[0.3em] px-2.5 py-0.5 rounded-full text-amber-700 bg-amber-100">공지사항</span>
                            <div class="flex-1 min-w-0 overflow-hidden whitespace-nowrap">
                                <div v-if="previewTexts.length" :key="previewKey" class="nt-marquee" :style="{ animationDuration: `${previewSec}s` }">
                                    <span v-for="(t, i) in previewTexts" :key="i">◆ {{ t }}</span>
                                </div>
                                <span v-else class="text-sm text-gray-400">오늘 보일 공지가 없습니다.</span>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <!-- 공지 목록 -->
            <section class="border border-gray-200 rounded">
                <div class="px-4 py-2 bg-gray-50/70 border-b border-gray-200 flex items-center gap-2">
                    <span class="text-sm font-semibold text-gray-700">공지 목록</span>
                    <span class="text-xs text-gray-400">{{ rows.length }}건 · 오늘 보임 {{ previewTexts.length }}건 · 끌어서 순서를 바꿉니다</span>
                    <div class="flex-1"></div>
                    <BaseButton v-if="canWrite" variant="secondary" @click="addRow">+ 공지 추가</BaseButton>
                </div>
                <table class="w-full text-sm table-fixed">
                    <colgroup><col class="w-8"><col class="w-14"><col><col class="w-[22rem]"><col class="w-24"><col class="w-24"><col class="w-12"></colgroup>
                    <thead class="text-xs text-gray-500 bg-gray-50">
                        <tr><th></th><th class="px-2 py-1.5">순서</th><th class="px-2 py-1.5 text-left">내용</th><th class="px-2 py-1.5">게시 기간 <span class="font-normal text-gray-400">( 비우면 항상 )</span></th><th class="px-2 py-1.5">사용</th><th class="px-2 py-1.5">오늘</th><th></th></tr>
                    </thead>
                    <tbody>
                        <tr v-if="!rows.length"><td colspan="7" class="px-3 py-6 text-center text-gray-400">공지가 없습니다.<template v-if="canWrite"> [+ 공지 추가] 로 넣으세요.</template></td></tr>
                        <tr v-for="(r, i) in rows" :key="r._key" class="border-t align-middle" :class="[dragIndex === i ? 'opacity-40' : '', r.is_use !== 'Y' ? 'bg-gray-50/60' : '']"
                            :draggable="canWrite" @dragstart="dragIndex = i" @dragover.prevent @drop="dropOn(i)" @dragend="dragIndex = null">
                            <td class="px-1 py-1.5 text-center text-gray-300" :class="canWrite ? 'cursor-move' : ''">≡</td>
                            <td class="px-2 py-1.5 text-center text-gray-500">{{ i + 1 }}</td>
                            <td class="px-2 py-1.5">
                                <BaseInput v-model="r.content" class="w-full" maxlength="200" placeholder="공지 내용 ( 200자까지 )" :disabled="!canWrite" />
                                <p v-if="errors[`notices.${i}.content`]" class="err">{{ errors[`notices.${i}.content`][0] }}</p>
                            </td>
                            <td class="px-2 py-1.5">
                                <div class="flex items-center gap-1">
                                    <BaseDatePicker v-model="r.start_date" clearable class="flex-1" placeholder="처음부터" :disabled="!canWrite" />
                                    <span class="text-gray-400">~</span>
                                    <BaseDatePicker v-model="r.end_date" clearable class="flex-1" placeholder="끝없이" :disabled="!canWrite" />
                                </div>
                                <p v-if="errors[`notices.${i}.end_date`]" class="err">{{ errors[`notices.${i}.end_date`][0] }}</p>
                            </td>
                            <!-- 사용 · 오늘 : 세로 가운데 ( 글자 기준선 정렬이면 1 ~ 2px 내려간다 — flex 로 · 11-27 ) -->
                            <td class="px-2 py-1.5">
                                <div class="flex items-center justify-center">
                                    <input type="checkbox" class="w-4 h-4 m-0" :checked="r.is_use === 'Y'" :disabled="!canWrite" @change="r.is_use = $event.target.checked ? 'Y' : 'N'" />
                                </div>
                            </td>
                            <td class="px-2 py-1.5 text-xs">
                                <div class="flex items-center justify-center leading-none" :class="STATE_CLASS[stateOf(r)]">{{ STATE_LABEL[stateOf(r)] }}</div>
                            </td>
                            <td class="px-1 py-1.5 text-center">
                                <button v-if="canWrite && (!r.notice_idx || canDelete)" type="button" class="text-gray-400 hover:text-red-500" title="지우기 ( 저장할 때 삭제 )" @click="rows.splice(i, 1)">✕</button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </section>
        </div>
    </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import AppLayout from '@core/Layouts/AppLayout.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import { useToast, failMsg } from '@core/Composables/useToast';
import { NOTICE_DEFAULT_SEC } from '@core/Components/Monitor/monitorNotice';

defineOptions({ layout: AppLayout });

const page      = usePage();
const myPerm    = computed(() => page.props.permissions?.[page.props.menuCode] ?? {});
const canWrite  = computed(() => myPerm.value.can_write === true);
const canDelete = computed(() => myPerm.value.can_delete === true);
const { showFlash } = useToast();

const MIN_SEC = 10;
const MAX_SEC = 600;

const loading   = ref(true);
const saving    = ref(false);
const errors    = ref({});
const rows      = ref([]);
const noticeSec = ref('');
const original  = ref('');
let keySeq = 0;

const toRow = (n) => ({ _key: ++keySeq, notice_idx: n.notice_idx ?? null, content: n.content ?? '', start_date: n.start_date ?? '', end_date: n.end_date ?? '', is_use: n.is_use ?? 'Y' });
const snapshot = () => JSON.stringify({ s: String(noticeSec.value ?? ''), r: rows.value.map(({ _key, ...r }) => r) });
const dirty = computed(() => !loading.value && snapshot() !== original.value);

function apply(data) {
    rows.value = (data.notices ?? []).map(toRow);
    noticeSec.value = data.notice_sec ?? '';
    original.value = snapshot();
}

// 오늘 상태 ( 모니터링에 보이는지 )
const today = () => { const d = new Date(); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`; };
function stateOf(r) {
    if (r.is_use !== 'Y') return 'OFF';
    const t = today();
    if (r.start_date && r.start_date > t) return 'WAIT';
    if (r.end_date && r.end_date < t) return 'END';
    return 'ON';
}
const STATE_LABEL = { ON: '보임', WAIT: '예정', END: '지남', OFF: '숨김' };
const STATE_CLASS = { ON: 'text-green-600 font-semibold', WAIT: 'text-blue-600', END: 'text-gray-400', OFF: 'text-gray-400' };

// 미리보기 = 오늘 보일 공지 · 흐름 시간
const previewTexts = computed(() => rows.value.filter(r => stateOf(r) === 'ON' && r.content.trim()).map(r => r.content.trim()));
const previewSec   = computed(() => {
    const n = Number(noticeSec.value);
    return n >= MIN_SEC && n <= MAX_SEC ? n : NOTICE_DEFAULT_SEC;
});
const previewKey = computed(() => `${previewSec.value}|${previewTexts.value.join('|')}`);   // 바뀌면 처음부터 다시 흐른다

// 목록
function addRow() { rows.value.push(toRow({})); }
const dragIndex = ref(null);
function dropOn(i) {
    const from = dragIndex.value;
    dragIndex.value = null;
    if (from === null || from === i) return;
    const [r] = rows.value.splice(from, 1);
    rows.value.splice(i, 0, r);
}

async function load() {
    loading.value = true;
    try {
        const { data } = await window.axios.get(route('config.notice.data'));
        apply(data);
    } catch (e) {
        showFlash(failMsg(e, '공지사항을 불러오지 못했습니다.'), true);
    } finally {
        loading.value = false;
    }
}

async function save() {
    saving.value = true;
    errors.value = {};
    try {
        const { data } = await window.axios.post(route('config.notice.save'), {
            notices: rows.value.map(r => ({ notice_idx: r.notice_idx, content: r.content, start_date: r.start_date || null, end_date: r.end_date || null, is_use: r.is_use })),
            notice_sec: noticeSec.value === '' || noticeSec.value === null ? null : Number(noticeSec.value),
        });
        apply(data);
        showFlash('공지사항을 저장했습니다.');
    } catch (e) {
        if (e.response?.status === 422) errors.value = e.response.data.errors ?? {};
        showFlash(failMsg(e, '저장하지 못했습니다.'), true);
    } finally {
        saving.value = false;
    }
}

onMounted(load);
</script>

<style scoped>
.err { margin-top: 2px; font-size: 12px; color: #dc2626; }
.nt-marquee { display: inline-block; padding-left: 100%; font-size: 14px; font-weight: 600; color: #374151; animation: nt-marquee 30s linear infinite; }
.nt-marquee span { margin-right: 3rem; }
@keyframes nt-marquee { from { transform: translateX(0); } to { transform: translateX(-100%); } }
</style>
