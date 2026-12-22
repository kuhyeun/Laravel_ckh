<!-- 상단 종 ( 내 알림 · 11-13 ) — 안 읽은 수 뱃지 · 누르면 안 읽은 알림 최신 10건 ( 12-22 — 읽으면 목록에서 빠진다 · 읽은 알림은 [전체 보기] )
     - 알림을 누르면 읽음 표시 후 그 화면으로 ( 주소 ?kw=문서번호 — SearchBar 가 검색어로 받는다 )
     - [전체 보기] ( 11-23 ) : 내 알림 전체 창( NotificationInbox — 기간 · 종류 · 검색 · 페이지 ) · 알림관리 메뉴는 받기 설정( 관리자 )
     - 새로 고침 : 1분마다( 탭이 보일 때만 ) · 화면을 옮길 때 · 알림관리 화면이 'mes:notifications' 를 쏠 때
       ( 12-04 · 가볍게 ) ① 지난 응답의 버전( v )을 보내 바뀐 게 없으면 서버가 빈 응답( 204 ) — 쿼리 한 번
                         ② 탭으로 돌아오거나 창을 다시 볼 때 바로 한 번 → 간격은 2분
                         ③ 키보드 · 마우스 입력이 10분 넘게 없으면 5분 간격 ( 입력이 생기면 바로 2분으로 · 이 탭의 입력만 본다 — 세션 만료 기준과는 따로 ) -->
<template>
    <div ref="root" class="relative mr-3">
        <button id="alarm" type="button" class="relative flex items-center text-gray-700 hover:text-blue-500" title="알림" @click="toggle">
            <BellIcon class="h-6 w-6" />
            <span v-if="unread > 0"
                class="absolute -top-1 -right-[6px] bg-red-500 text-white text-[10px] font-bold rounded-full min-w-[16px] h-4 flex items-center justify-center px-1 leading-none">
                {{ unread > 99 ? '99+' : unread }}
            </span>
        </button>

        <div v-if="open" class="absolute right-0 top-9 z-50 w-[380px] bg-white border border-gray-200 rounded-md shadow-lg font-normal">
            <div class="flex items-center justify-between px-3 py-2 border-b border-gray-100">
                <span class="text-sm font-semibold text-gray-700">알림 <span class="text-xs text-gray-400">안 읽음 {{ unread }}<template v-if="unread > rows.length"> · 최신 {{ rows.length }}건</template></span></span>
                <button type="button" class="text-xs text-blue-600 hover:underline disabled:text-gray-300 disabled:no-underline" :disabled="!unread" @click="readAll">모두 읽음</button>
            </div>
            <div class="max-h-[420px] overflow-auto">
                <p v-if="!rows.length" class="px-3 py-8 text-center text-xs text-gray-400">{{ loading ? '불러오는 중…' : '새 알림이 없습니다.' }}</p>
                <button v-for="n in rows" :key="n.notification_idx" type="button"
                    class="w-full text-left px-3 py-2 border-b border-gray-50 hover:bg-blue-50/60 flex gap-2"
                    :class="n.read_at ? 'opacity-60' : ''" @click="go(n)">
                    <span class="mt-1.5 w-2 h-2 rounded-full shrink-0" :class="n.read_at ? 'bg-transparent' : 'bg-blue-500'"></span>
                    <span class="min-w-0 flex-1">
                        <span class="flex items-center gap-1.5">
                            <span class="text-[11px] px-1.5 py-px rounded font-semibold" :class="kindClass(n.kind)">{{ n.kind_name }}</span>
                            <span class="text-[11px] text-gray-400 ml-auto shrink-0">{{ ago(n.created_at) }}</span>
                        </span>
                        <span class="block text-sm text-gray-800 truncate mt-0.5" :class="n.read_at ? '' : 'font-semibold'">{{ n.title }}</span>
                        <span v-if="n.body" class="block text-xs text-gray-500 truncate">{{ n.body }}</span>
                    </span>
                </button>
            </div>
            <div class="px-3 py-2 text-right border-t border-gray-100">
                <button type="button" class="text-xs text-gray-600 hover:text-blue-600" @click="openAll">전체 보기 →</button>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, onMounted, onBeforeUnmount } from 'vue';
import { route } from 'ziggy-js';
import { router } from '@inertiajs/vue3';
import { BellIcon } from '@heroicons/vue/24/outline';
import { useToast } from '@core/Composables/useToast';
import { useModalStore } from '@core/Stores/modalStore';
import NotificationInbox from '@core/Components/Layout/NotificationInbox.vue';

const POLL_MS      = 120_000;   // 평소 2분 ( 탭으로 돌아올 때 바로 한 번 묻는다 )
const IDLE_POLL_MS = 300_000;   // 입력이 없을 때 5분
const IDLE_AFTER   = 600_000;   // 10분 입력 없으면 「쉬는 중」
const TICK_MS      = 15_000;    // 이 간격으로 묻을 때가 됐는지 본다
let ver = '';                   // 지난 응답의 버전 ( 서버 v )
let lastInput = Date.now();     // 이 탭의 마지막 키보드 · 마우스 입력
// 종류 색 : 끝말로 ( 출하 결재 · 나중의 다른 결재 같이 — NotificationService::KINDS )
const KIND_CLASS = {
    _REQUEST:  'bg-amber-100 text-amber-800',
    _APPROVED: 'bg-green-100 text-green-800',
    _REJECTED: 'bg-red-100 text-red-700',
    // 업무 알림 ( 11-27 ) : 등록 · 입고 = 파랑 · 수정 = 보라 · 완료 = 초록
    _CREATED:  'bg-blue-100 text-blue-800',
    _RECEIVED: 'bg-blue-100 text-blue-800',
    _UPDATED:  'bg-violet-100 text-violet-800',
    _DONE:     'bg-green-100 text-green-800',
    _CANCELED: 'bg-red-100 text-red-700',
};
const kindClass = (kind) => Object.entries(KIND_CLASS).find(([end]) => kind?.endsWith(end))?.[1] ?? 'bg-gray-100 text-gray-600';

const modalStore = useModalStore();
const { showFlash } = useToast();
const root    = ref(null);
const open    = ref(false);
const unread  = ref(0);
const rows    = ref([]);
const loading = ref(false);


let lastAt = 0;   // 마지막으로 물은 때
async function refresh() {
    lastAt = Date.now();
    loading.value = true;
    try {
        const res = await window.axios.get(route('common.notifications.summary'), { params: ver ? { v: ver } : {} });
        if (res.status === 204 || !res.data) return;   // 바뀐 것 없음
        unread.value = res.data.unread ?? 0;
        rows.value   = res.data.rows ?? [];
        ver          = res.data.v ?? '';
    } catch (e) {
        /* 세션이 끊긴 경우 등 — 종만 조용히 */
    } finally {
        loading.value = false;
    }
}

function toggle() {
    open.value = !open.value;
    if (open.value) { ver = ''; refresh(); }   // 펼칠 때는 늘 새로 ( 지난 몇 분 전 · 읽음 표시 )
}

async function go(n) {
    open.value = false;
    if (!n.read_at) {
        try {
            const { data } = await window.axios.post(route('common.notifications.read', n.notification_idx));
            unread.value = data.unread ?? unread.value;
            rows.value = rows.value.filter(x => x.notification_idx !== n.notification_idx);   // 읽으면 목록에서 뺀다
            ver = '';   // 다음에 열 때 그 밑의 안 읽은 알림을 채운다
        } catch (e) { /* 읽음 표시를 못 해도 이동은 */ }
    }
    if (n.url) router.visit(n.url);
    else showFlash('이동할 화면이 없거나 그 화면의 권한이 없습니다.', true);
}

async function readAll() {
    try {
        const { data } = await window.axios.post(route('common.notifications.readAll'));
        unread.value = data.unread ?? 0;
        rows.value = [];
        window.dispatchEvent(new CustomEvent('mes:notifications', { detail: { unread: unread.value, from: 'bell' } }));
        ver = '';
    } catch (e) {
        showFlash('읽음 표시를 하지 못했습니다.', true);
    }
}

function openAll() {
    open.value = false;
    modalStore.open(NotificationInbox, { modalTitle: '내 알림' }, { size: 'full' });
}

// 몇 분 전 ( 하루 넘으면 날짜 )
function ago(at) {
    if (!at) return '';
    const t = new Date(at.replace(' ', 'T'));
    const s = Math.floor((Date.now() - t.getTime()) / 1000);
    if (s < 60) return '방금';
    if (s < 3600) return `${Math.floor(s / 60)}분 전`;
    if (s < 86400) return `${Math.floor(s / 3600)}시간 전`;
    return at.slice(5, 16);
}

function onDocClick(e) {
    if (open.value && root.value && !root.value.contains(e.target)) open.value = false;
}
function onKey(e) {
    if (e.key === 'Escape') open.value = false;
}
function onChanged(e) {
    if (e.detail?.from === 'bell') return;
    if (typeof e.detail?.unread === 'number') unread.value = e.detail.unread;
    ver = '';   // 다른 화면에서 읽음 · 지움 — 다음엔 새로 받는다
    if (open.value) refresh();
}

let timer = null;
let offNavigate = null;
// 묻을 때가 됐나 ( TICK_MS 마다 ) — 탭이 보일 때만 · 입력이 오래 없으면 간격을 늘린다
function tick() {
    if (document.visibilityState !== 'visible' || loading.value) return;
    const gap = Date.now() - lastInput > IDLE_AFTER ? IDLE_POLL_MS : POLL_MS;
    if (Date.now() - lastAt >= gap) refresh();
}
// 탭으로 돌아오거나 창을 다시 볼 때 — 바로 한 번 ( 방금 물었으면 건너뜀 )
function onVisible() {
    if (document.visibilityState === 'visible' && !loading.value && Date.now() - lastAt > 3000) refresh();
}
// 이 탭의 입력 — 쉬다가 다시 움직이면 늦게 물은 만큼 바로 확인
let inputThrottle = 0;
function onInput() {
    const now = Date.now();
    if (now - inputThrottle < 5000) return;
    inputThrottle = now;
    const wasIdle = now - lastInput > IDLE_AFTER;
    lastInput = now;
    if (wasIdle && now - lastAt > POLL_MS) refresh();
}
const INPUT_EVENTS = ['pointerdown', 'keydown', 'wheel'];

onMounted(() => {
    refresh();
    timer = setInterval(tick, TICK_MS);
    document.addEventListener('visibilitychange', onVisible);
    window.addEventListener('focus', onVisible);
    INPUT_EVENTS.forEach(ev => window.addEventListener(ev, onInput, { passive: true, capture: true }));
    // 화면을 옮길 때 — 방금( 3초 안 ) 물었거나 묻는 중이면 건너뛴다 ( 12-04 · 처음 열 때 mounted 와 navigate 가 같이 와 두 번 물었다 )
    offNavigate = router.on('navigate', () => { if (!loading.value && Date.now() - lastAt > 3000) refresh(); });
    document.addEventListener('mousedown', onDocClick);
    document.addEventListener('keydown', onKey);
    window.addEventListener('mes:notifications', onChanged);
});
onBeforeUnmount(() => {
    clearInterval(timer);
    document.removeEventListener('visibilitychange', onVisible);
    window.removeEventListener('focus', onVisible);
    INPUT_EVENTS.forEach(ev => window.removeEventListener(ev, onInput, { capture: true }));
    offNavigate?.();
    document.removeEventListener('mousedown', onDocClick);
    document.removeEventListener('keydown', onKey);
    window.removeEventListener('mes:notifications', onChanged);
});
</script>
