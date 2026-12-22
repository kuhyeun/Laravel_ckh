<!-- 공지사항 ( 1019 · 11-27 ) / 기준정보관리 > 공지사항 — 모니터링 화면 아래에 흐르는 공지
     - 공지 설정 : 흐름 시간( 한 바퀴 초 · 기본 45초 — 비우면 기본 ) + 미리보기( 오늘 게시될 공지가 실제처럼 흐른다 )
     - 공지 목록 : 순서( 끌어 옮기기 ) · 내용 · 게시 기간( 비우면 항상 ) · 사용( 끄면 숨김 ) — 모니터링에는 오늘 게시 · 사용인 것만 ◆ 로 이어 붙인다
     - [저장] 한 번에 목록 · 흐름 시간 모두 ( 목록에서 지운 공지는 저장할 때 삭제 — 삭제 권한 )
     - 모니터링 화면은 5분마다 다시 불러온다 ( MonitorLayout )
     - 긴급 공지 ( 11-27 ) : 내용 + 띄울 시간( 5 · 10 · 30 · 60분 · 직접 ) → [지금 띄우기] — 모니터링이 10초마다 확인해 처음 10초는 화면 가운데 크게 · 그 뒤 위쪽 띠 · 시간이 끝나면 사라짐
       한 번에 하나 ( 새로 띄우면 앞의 것은 끝남 ) · [내리기] 로 일찍 끝냄 · 목록 [저장] 과는 따로 바로 반영 · 최근 5건 기록 -->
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
            <!-- 긴급 공지 ( 11-27 ) -->
            <section class="border rounded" :class="urgent ? 'border-red-300' : 'border-gray-200'">
                <div class="px-4 py-2 border-b flex items-center gap-2" :class="urgent ? 'bg-red-50 border-red-200' : 'bg-gray-50/70 border-gray-200'">
                    <span class="text-sm font-semibold" :class="urgent ? 'text-red-700' : 'text-gray-700'">⚠ 긴급 공지</span>
                    <!-- <span class="text-xs text-gray-400">모니터링 화면 가운데에 10초 동안 크게 → 끝날 때까지 위쪽 띠 · 모니터에는 10초 안에 뜹니다</span> -->
                    <div class="flex-1"></div>
                    <!-- 지난 긴급 공지 ( 12-03 · 전에는 아래에 최근 5건을 한 줄로 늘어놓아 읽기 어려웠다 → 작은 목록 창 · 날짜 정렬 ) -->
                    <button v-if="urgentCount" type="button" class="inline-flex items-center gap-1 h-[26px] px-2 rounded border border-gray-300 bg-white text-xs text-gray-600 hover:border-blue-400 hover:text-blue-700" @click="openUrgentHistory">
                        지난 긴급 공지 <b class="text-gray-800">{{ urgentCount }}</b>건
                    </button>
                </div>
                <div class="p-4 space-y-3">
                    <!-- 띄우는 중 -->
                    <div v-if="urgent" class="flex items-center gap-3 px-3 py-2 rounded bg-red-50 border border-red-200">
                        <span class="relative flex h-2.5 w-2.5 shrink-0"><span class="absolute inline-flex h-full w-full rounded-full bg-red-400 opacity-75 animate-ping"></span><span class="relative inline-flex h-2.5 w-2.5 rounded-full bg-red-500"></span></span>
                        <span class="text-xs font-semibold text-red-700 shrink-0">띄우는 중</span>
                        <span class="flex-1 min-w-0 truncate text-sm font-semibold text-gray-800" :title="urgent.content">{{ urgent.content }}</span>
                        <span class="text-xs text-gray-500 tabular-nums shrink-0">{{ urgent.start }} ~ {{ urgent.end }} · 남은 {{ urgentLeftText }}</span>
                        <BaseButton v-if="canWrite" size="sm" variant="danger" :disabled="urgentBusy" @click="stopUrgent">내리기</BaseButton>
                    </div>
                    <template v-if="canWrite">
                        <div class="flex items-center gap-3">
                            <label for="urgent-text" class="w-20 shrink-0 text-sm text-gray-600 font-semibold">내용</label>
                            <BaseInput id="urgent-text" v-model="urgentForm.content" class="flex-1" maxlength="200" placeholder="예: 2라인 정전 — 작업을 멈추고 대기하세요" @keydown.enter.prevent="sendUrgent" />
                        </div>
                        <p v-if="urgentErrors.content" class="err pl-[5.75rem]">{{ urgentErrors.content[0] }}</p>
                        <div class="flex items-center gap-3 flex-wrap">
                            <span class="w-20 shrink-0 text-sm text-gray-600 font-semibold">띄울 시간</span>
                            <span class="inline-flex rounded border border-gray-300 overflow-hidden text-sm">
                                <button v-for="m in URGENT_MINUTES" :key="m" type="button" class="px-3 h-[30px]" :class="urgentForm.minutes === m && !urgentForm.custom ? 'bg-red-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50'"
                                    @click="urgentForm.minutes = m; urgentForm.custom = ''">{{ m >= 60 ? `${m / 60}시간` : `${m}분` }}</button>
                            </span>
                            <span class="text-sm text-gray-500">직접</span>
                            <BaseInput v-model="urgentForm.custom" type="number" min="1" :max="URGENT_MAX" class="w-20" placeholder="분" />
                            <span class="text-sm text-gray-500">분</span>
                            <div class="flex-1"></div>
                            <BaseButton variant="danger" :disabled="urgentBusy || !urgentForm.content.trim()" @click="sendUrgent">{{ urgent ? '바꿔서 띄우기' : '지금 띄우기' }}</BaseButton>
                        </div>
                        <p v-if="urgentErrors.minutes" class="err pl-[5.75rem]">{{ urgentErrors.minutes[0] }}</p>
                    </template>
                </div>
            </section>

            <!-- 공지 설정 -->
            <section class="border border-gray-200 rounded">
                <div class="px-4 py-2 bg-gray-50/70 border-b border-gray-200">
                    <span class="text-sm font-semibold text-gray-700">공지 설정</span>
                </div>
                <div class="p-4 space-y-3">
                    <div class="flex items-center gap-3">
                        <label for="notice-sec" class="w-28 shrink-0 text-sm text-gray-600 font-semibold">흐름 시간</label>
                        <BaseInput id="notice-sec" v-model="noticeSec" type="number" :min="MIN_SEC" :max="MAX_SEC" step="1" class="w-28" :placeholder="`기본 ${NOTICE_DEFAULT_SEC}`" :disabled="!canWrite" @blur="fitSec" @keydown.enter="fitSec" />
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
                <LineTable :columns="rowColumns" :empty="!rows.length" :empty-text="`공지가 없습니다.${canWrite ? ' [+ 공지 추가] 로 넣으세요.' : ''}`" size="sm" class="border-0 rounded-none">
                    <tr v-for="(r, i) in rows" :key="r._key" class="align-middle" :class="[dragIndex === i ? 'opacity-40' : '', r.is_use !== 'Y' ? 'bg-gray-50/60' : '']"
                        :draggable="canWrite" @dragstart="dragIndex = i" @dragover.prevent @drop="dropOn(i)" @dragend="dragIndex = null">
                        <td class="px-1 py-1.5 text-center text-gray-300" :class="canWrite ? 'cursor-move' : ''">≡</td>
                        <td class="px-2 py-1.5 text-center text-gray-500">{{ i + 1 }}</td>
                        <td class="px-2 py-1.5">
                            <BaseInput v-model="r.content" class="w-full" maxlength="200" placeholder="공지 내용 ( 200자까지 )" :disabled="!canWrite" />
                            <p v-if="errors[`notices.${i}.content`]" class="err">{{ errors[`notices.${i}.content`][0] }}</p>
                        </td>
                        <td class="px-2 py-1.5">
                            <div class="flex items-center gap-1">
                                <BaseDatePicker v-model="r.start_date" mode="datetime" clearable class="flex-1" placeholder="처음부터" :disabled="!canWrite" />
                                <span class="text-gray-400">~</span>
                                <BaseDatePicker v-model="r.end_date" mode="datetime" clearable class="flex-1" placeholder="끝없이" :disabled="!canWrite" />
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
                </LineTable>
            </section>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted, onBeforeUnmount } from 'vue';
import { showAlert } from '@core/Utils/message';
import { usePage } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import AppLayout from '@core/Layouts/AppLayout.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import { useToast, failMsg } from '@core/Composables/useToast';
import { NOTICE_DEFAULT_SEC } from '@core/Components/Monitor/monitorNotice';
import UrgentHistoryModal from '@core/Components/Config/UrgentHistoryModal.vue';
import LineTable from '@core/Components/Common/LineTable.vue';
import { useModalStore } from '@core/Stores/modalStore';

// 공지 표의 열 ( LineTable ) — 줄의 <td> 순서 · 조건과 같아야 한다
const rowColumns = [
    { key: 'grip',    label: '',          width: 'w-8' },
    { key: 'no',      label: '순서',      width: 'w-14' },
    { key: 'content', label: '내용',      align: 'left' },
    { key: 'period',  label: '게시 기간', width: 'w-[28rem]', note: '( 비우면 항상 )' },
    { key: 'use',     label: '사용',      width: 'w-24' },
    { key: 'today',   label: '오늘',      width: 'w-24' },
    { key: 'del',     label: '',          width: 'w-12' },
];

const modalStore = useModalStore();

defineOptions({ layout: AppLayout });

const page      = usePage();
const myPerm    = computed(() => page.props.permissions?.[page.props.menuCode] ?? {});
const canWrite  = computed(() => myPerm.value.can_write === true);
const canDelete = computed(() => myPerm.value.can_delete === true);
const { showFlash } = useToast();

const MIN_SEC = 10;
const MAX_SEC = 180;   // 12-22 : 600 → 180 ( 서버 NoticeController::MAX_SEC 와 맞출 것 )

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
    applyUrgent(data);
}

// ---- 긴급 공지 ( 11-27 ) — 목록 [저장] 과 따로 바로 반영 ----
const URGENT_MINUTES = [5, 10, 30, 60];
const URGENT_MAX     = 1440;
const urgent       = ref(null);     // 띄우는 중 { content, start, end, remain_sec, … }
const urgentAt     = ref(0);
const urgentCount  = ref(0);   // 지난 긴급 공지 건수 ( 12-03 · 목록은 UrgentHistoryModal )
const urgentBusy   = ref(false);
const urgentErrors = ref({});
const urgentForm   = reactive({ content: '', minutes: 10, custom: '' });
const nowMs = ref(Date.now());
let nowTimer = null;
onMounted(() => { nowTimer = setInterval(() => { nowMs.value = Date.now(); if (urgent.value && urgentLeft.value <= 0) urgent.value = null; }, 1000); });
onBeforeUnmount(() => clearInterval(nowTimer));
const urgentLeft = computed(() => urgent.value ? Math.max(0, urgent.value.remain_sec - (nowMs.value - urgentAt.value) / 1000) : 0);
const urgentLeftText = computed(() => {
    const s = Math.ceil(urgentLeft.value);
    if (s >= 3600) return `${Math.floor(s / 3600)}시간 ${Math.floor((s % 3600) / 60)}분`;
    return s >= 60 ? `${Math.floor(s / 60)}분 ${s % 60}초` : `${s}초`;
});
function applyUrgent(data) {
    urgent.value = data.urgent ?? null;
    urgentAt.value = Date.now();
    urgentCount.value = data.urgent_count ?? 0;
}
async function sendUrgent() {
    if (urgentBusy.value || !urgentForm.content.trim()) return;
    const minutes = urgentForm.custom !== '' && urgentForm.custom !== null ? Number(urgentForm.custom) : urgentForm.minutes;
    if (urgent.value) {
        const r = await showAlert('긴급 공지', '지금 띄우는 긴급 공지를 내리고 새 공지로 바꿉니다.', 'question', 'confirm');
        if (!r.isConfirmed) return;
    }
    urgentBusy.value = true;
    urgentErrors.value = {};
    try {
        const { data } = await window.axios.post(route('config.notice.urgent'), { content: urgentForm.content, minutes });
        applyUrgent(data);
        urgentForm.content = ''; urgentForm.custom = '';
        showFlash(`긴급 공지를 띄웠습니다. ( ${minutes}분 · 모니터에는 10초 안에 )`);
    } catch (e) {
        if (e.response?.status === 422) urgentErrors.value = e.response.data.errors ?? {};
        showFlash(failMsg(e, '긴급 공지를 띄우지 못했습니다.'), true);
    } finally {
        urgentBusy.value = false;
    }
}
// 지난 긴급 공지 창 — 줄을 누르면 그 내용을 입력 칸에 ( 쓰기 권한일 때 )
function openUrgentHistory() {
    modalStore.open(UrgentHistoryModal, {
        modalTitle: '지난 긴급 공지',
        onReuse: canWrite.value ? (content) => { urgentForm.content = content; } : null,
    }, { size: 'lg' });
}
async function stopUrgent() {
    const r = await showAlert('긴급 공지', '띄우는 중인 긴급 공지를 내립니다.', 'warning', 'confirm');
    if (!r.isConfirmed) return;
    urgentBusy.value = true;
    try {
        const { data } = await window.axios.post(route('config.notice.urgentStop'));
        applyUrgent(data);
        showFlash('긴급 공지를 내렸습니다. ( 모니터에서는 10초 안에 사라집니다 )');
    } catch (e) {
        showFlash(failMsg(e, '긴급 공지를 내리지 못했습니다.'), true);
    } finally {
        urgentBusy.value = false;
    }
}

// 오늘 상태 ( 모니터링에 보이는지 )
// 지금 ( 칸 값과 같은 형식 2026-11-27T09:00 — 문자열 비교 · 게시 기간에 시간까지 · 11-27 )
const p2 = (n) => String(n).padStart(2, '0');
const today = () => { const d = new Date(); return `${d.getFullYear()}-${p2(d.getMonth() + 1)}-${p2(d.getDate())}T${p2(d.getHours())}:${p2(d.getMinutes())}`; };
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
// 범위 밖 · 소수는 칸을 벗어날 때 범위 안 정수로 맞춘다 ( 12-22 — 전에는 그대로 두어 미리보기만 기본 45초로 흘렀다 ) · 비우면 기본
const clampSec = (v) => Math.min(MAX_SEC, Math.max(MIN_SEC, Math.round(v)));
function fitSec() {
    if (noticeSec.value === '' || noticeSec.value === null) return;
    const n = Number(noticeSec.value);
    noticeSec.value = Number.isFinite(n) && n > 0 ? String(clampSec(n)) : '';
}
const previewSec   = computed(() => {
    if (noticeSec.value === '' || noticeSec.value === null) return NOTICE_DEFAULT_SEC;
    const n = Number(noticeSec.value);
    return Number.isFinite(n) && n > 0 ? clampSec(n) : NOTICE_DEFAULT_SEC;   // 치는 중에도 저장될 값으로 흐른다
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
            notice_sec: (fitSec(), noticeSec.value === '' || noticeSec.value === null ? null : Number(noticeSec.value)),   // 칸에서 바로 [저장] 해도 맞춘 값으로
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
