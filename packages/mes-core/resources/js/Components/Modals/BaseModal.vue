<template>
    <teleport to="body">
        <div v-for="modal in modalStore.modals" :key="modal.id">
            <div
                class="modal-overlay fixed inset-0 w-full h-full bg-white/30 backdrop-blur-[1px] flex justify-center items-start"
                :class="{ 'modal-closing': modal.closing, 'modal-min': modal.min && !modal.hiding, 'modal-hiding': modal.hiding }"
                :data-modal-id="modal.id"
                :style="{ zIndex: 1000 + (zRank[modal.id] ?? 0) }"
                @click.self="handleOverlayClick(modal)"
            >
                <!-- 11-25 : 머리 · 본문 두 칸 — 머리는 끝까지 색칠( 연한 파랑 ) · 본문만 여백 p-3 · 본문만 스크롤( 제목 고정 ) -->
                <div class="modal-inner w-full flex flex-col bg-white rounded-[8px] shadow-[0_5px_15px_rgba(0,0,0,0.5)] overflow-hidden" :class="`size-${modal.size}`"
                    :style="innerStyle(modal)">
                    <!-- 제목 줄을 끌면 창이 움직인다 · 두 번 누르면 제자리 ( 12-07 ) -->
                    <div class="modal-head shrink-0 flex items-center gap-2 px-4 py-2.5 bg-blue-50 border-b border-blue-100 cursor-move select-none touch-none"
                        @pointerdown="dragStart($event, modal)" @pointermove="dragMove" @pointerup="dragEnd" @pointercancel="dragEnd" @lostpointercapture="dragEnd" @dblclick="dragReset($event, modal)">
                        <div class="flex-1 min-w-0 truncate font-bold text-[17px] text-gray-800" :title="modal.props?.modalTitle">{{ modal.props?.modalTitle }}</div>
                        <!-- <button class="list_config mr-1">
                            <Cog6ToothIcon class="w-[24px] h-[24px]" />
                        </button> -->
                        <!-- 최소화 ( 12-07 ) : 아래 막대로 내린다 · 겹쳐 뜬 창은 같이 -->
                        <button type="button" class="min_btn shrink-0 cursor-pointer rounded p-0.5 text-gray-500 hover:text-gray-800 hover:bg-blue-100" title="최소화" @click="minimize">
                            <MinusIcon class="w-[22px] h-[22px]" />
                        </button>
                        <button class="close_btn shrink-0 cursor-pointer rounded p-0.5 text-gray-500 hover:text-gray-800 hover:bg-blue-100" @click="modalStore.close(modal.id)">
                            <XMarkIcon class="w-[22px] h-[22px]" />
                        </button>
                    </div>

                    <div class="modal-body flex-1 min-h-0 flex flex-col p-3 overflow-y-auto">
                        <!-- !mt-0 : 화면들 첫 줄의 mt-3 은 제목과 띄우던 간격 — 머리가 따로라 필요 없다
                             줄어들지 않게( flex 1 0 auto · 11-25 ) — 화면 맨 위에 min-h-0 이 있으면 본문 높이에 맞춰 줄어들고 넘친 내용( 단추 줄 )이
                             상자 밖으로 삐져나와 아래 이름표와 겹쳤다 ( 거래처 수정 + 입고검사 칸 ) → 본문이 스크롤
                             전체 화면( size-full · 높이 고정 )만 예전처럼 줄여서 화면 안쪽이 나눠 쓴다 -->
                        <component
                            class="!mt-0"
                            :class="modal.size === 'full' ? 'flex-1 min-h-0' : 'flex-[1_0_auto]'"
                            :is="modal.component"
                            v-bind="modal.props"
                            @close="modalStore.close(modal.id)"
                        />
                        <!-- 이름표 줄 : 보일 때만 ( 빈 줄도 여백이 남아 창에 스크롤이 생겼다 · 11-25 ) · mt-3 = 단추 줄( ModalFooter )이 아래 여백만큼 내려온 자리 다음 -->
                        <div v-if="showSourceTag" class="flex justify-end mt-3 -mb-1.5 -mr-1.5"><DevSourceTag :name="sourceName(modal.component)" /></div>
                    </div>
                </div>
            </div>
        </div>
        <!-- 최소화한 창 막대 ( 12-07 ) — 누르면 다시 올라온다 · 떠 있는 창보다 위( 1040 ) · 확인창( 1060 )보다 아래 -->
        <div v-if="modalStore.minimized.length" class="min-bar fixed bottom-0 left-[242px] right-4 z-[1040] flex flex-wrap items-end gap-1.5 pointer-events-none">
            <button v-for="g in modalStore.minimized" :key="g.id" type="button" :data-min-id="g.id" :title="`${g.title} — 다시 열기`"
                class="min-tab pointer-events-auto h-9 max-w-[280px] px-3 inline-flex items-center gap-2 rounded-t-lg border border-b-0 border-blue-200 bg-blue-50 text-sm font-semibold text-gray-800 shadow-[0_-2px_8px_rgba(0,0,0,0.15)] hover:bg-blue-100"
                @click="restore(g.id, $event.currentTarget)">
                <span class="truncate">{{ g.title }}</span>
                <span v-if="g.count > 1" class="shrink-0 px-1.5 rounded-full bg-blue-200 text-xs text-blue-800">{{ g.count }}</span>
                <ChevronUpIcon class="w-4 h-4 shrink-0 text-gray-500" />
            </button>
        </div>
    </teleport>
</template>

<script setup>
import { computed, nextTick, onMounted, onUnmounted } from 'vue';
import { useModalStore } from '@core/Stores/modalStore';
import { XMarkIcon, MinusIcon, ChevronUpIcon, Cog6ToothIcon } from '@heroicons/vue/24/outline';
import DevSourceTag from '@core/Components/Common/DevSourceTag.vue';
import { router, usePage } from '@inertiajs/vue3';

const modalStore = useModalStore();
// 화면 파일 이름표 : 시스템 계정 + 시스템 설정 켬 ( DevSourceTag 와 같은 조건 )
const inertiaPage = usePage();
const showSourceTag = computed(() => inertiaPage.props.auth?.user?.user_level === 0 && inertiaPage.props.devSourceTag !== false);

// 모달 본체의 파일 이름 ( Vue SFC 가 붙이는 __name · 개발 서버는 __file 로 경로까지 )
const sourceName = (c) => {
    const file = c?.__file;
    if (file) {
        const i = file.indexOf('resources/js/');
        return i >= 0 ? file.slice(i + 'resources/js/'.length) : file.split('/').pop();
    }
    return c?.__name ? `${c.__name}.vue` : '';
};

// ---- 끌어 옮기기 ( 12-07 ) ----
//   left / top 으로 옮긴다 — transform 이면 창 안의 fixed 요소( 목록 · 달력 )가 창을 기준으로 놓여 어긋난다
//   제목 줄이 화면 밖으로 나가지 않게 막는다 ( 위로는 화면 끝까지 · 옆 · 아래는 일부가 남게 )
const KEEP_X = 120, KEEP_Y = 48;   // 화면 안에 남길 폭 · 높이( px )
let drag = null;

const innerStyle = (modal) => ({
    ...(modal.width ? { maxWidth: `${modal.width}px` } : {}),
    ...(modal.pos ? { position: 'relative', left: `${modal.pos.x}px`, top: `${modal.pos.y}px` } : {}),
});
const clamp = (v, min, max) => Math.min(Math.max(v, min), Math.max(min, max));

function dragStart(e, modal) {
    if (e.button !== 0 || e.target.closest('button')) return;
    const box = e.currentTarget.closest('.modal-inner').getBoundingClientRect();
    const x = modal.pos?.x ?? 0, y = modal.pos?.y ?? 0;
    drag = { modal, sx: e.clientX, sy: e.clientY, x, y, left: box.left - x, top: box.top - y, width: box.width };   // left · top = 제자리
    e.currentTarget.setPointerCapture(e.pointerId);   // 창 밖에서 놓아도 바깥 누름( 닫기 )이 되지 않게
}
function dragMove(e) {
    if (!drag) return;
    const dx = e.clientX - drag.sx, dy = e.clientY - drag.sy;
    if (!drag.moved && Math.hypot(dx, dy) < 4) return;   // 살짝 흔들린 누름은 무시
    drag.moved = true;
    drag.modal.pos = {
        x: clamp(drag.x + dx, KEEP_X - drag.left - drag.width, window.innerWidth - KEEP_X - drag.left),
        y: clamp(drag.y + dy, -drag.top, window.innerHeight - KEEP_Y - drag.top),
    };
}
function dragEnd() { drag = null; }
function dragReset(e, modal) {
    if (!e.target.closest('button')) modal.pos = null;
}
// 창 크기가 바뀌면 밖으로 나갈 수 있다 → 제자리로
const resetPos = () => modalStore.modals.forEach(m => { m.pos = null; });

// ---- 최소화 ( 12-07 ) ----
const zRank = computed(() => Object.fromEntries(modalStore.active.map((m, i) => [m.id, i])));
function minimize() {
    document.activeElement?.blur?.();   // 숨은 칸에 글자가 들어가지 않게
    const list = modalStore.active.filter(m => !m.closing);
    list.forEach(m => { m.hiding = true; });   // 내려가는 동안은 보이게
    modalStore.minimize();
    nextTick(() => {
        const tab = document.querySelector(`[data-min-id="${list[0]?.min}"]`)?.getBoundingClientRect();
        list.forEach(m => {
            const move = fly(m.id, tab, false);
            const done = () => { m.hiding = false; nextTick(() => move?.cancel()); };   // 숨긴 뒤에 움직임을 푼다 ( 먼저 풀면 제자리에 한 번 보인다 )
            if (move) move.finished.then(done, done); else done();
        });
    });
}
function restore(group, tabEl) {
    const tab  = tabEl.getBoundingClientRect();
    const list = modalStore.modals.filter(m => m.min === group);
    if (modalStore.top) minimize();   // 떠 있던 창은 대신 내려간다
    modalStore.restore(group);
    list.forEach(m => { m.hiding = false; });
    nextTick(() => list.forEach(m => fly(m.id, tab, true)));
}
// 창 ↔ 막대 움직임 — 어디로 내려갔는지 · 어디서 올라왔는지 보이게 ( up = 막대에서 올라옴 )
function fly(id, tab, up) {
    const el = document.querySelector(`[data-modal-id="${id}"] .modal-inner`);
    if (!el || !tab) return null;
    el.getAnimations().filter(a => !(a instanceof CSSAnimation)).forEach(a => a.cancel());   // 앞 움직임이 남아 있으면
    const box  = el.getBoundingClientRect();
    const x    = tab.left + tab.width / 2 - box.left - box.width / 2;
    const y    = tab.top + tab.height / 2 - box.top - box.height / 2;
    const full = { transform: 'none', opacity: 1 };
    const tiny = { transform: `translate(${x}px, ${y}px) scale(${tab.width / box.width}, ${tab.height / box.height})`, opacity: 0.4 };
    return el.animate(up ? [tiny, full] : [full, tiny], { duration: up ? 200 : 260, easing: up ? 'ease-out' : 'ease-in', fill: up ? 'none' : 'forwards' });
}

// 다른 화면으로 이동( 메뉴 · 같은 메뉴 다시 열기 )하려 하면 묻는다 — 창은 연 화면의 목록 · 권한과 이어져 있다
//   같은 화면에서 값만 다시 받는 것( router.reload )은 그대로
const guardVisit = (e) => {
    const v = e.detail.visit;
    if (!modalStore.minimized.length || v.method !== 'get' || v.prefetch) return;
    if (v.url.pathname === window.location.pathname && (v.preserveState || v.only?.length)) return;
    e.preventDefault();
    modalStore.confirmLeave().then(ok => {
        if (ok) router.visit(v.url.href, { replace: v.replace, preserveState: v.preserveState, preserveScroll: v.preserveScroll });
    });
};
// 그래도 화면이 바뀌었으면( 서버가 다른 곳으로 보냄 ) 닫는다
let lastPath = window.location.pathname;
const dropOnMove = () => {
    if (window.location.pathname !== lastPath) modalStore.dropMinimized();
    lastPath = window.location.pathname;
};
let offVisit = [];

const handleOverlayClick = (modal) => {
    if( modal.closeOnClickOutside ) {
        modalStore.close( modal.id );
    }
};

const handleKeydown = (e) => {
    const topModal = modalStore.active.at(-1);   // 최소화한 창은 Esc 로 닫히지 않는다
    if( e.key === 'Escape' && topModal ) {
        
        if( topModal.closeOnEsc ) {
            modalStore.close(); // 최상단 모달을 닫습니다.
        }
    }
};

// 뒤로 · 앞으로 가기 ( 11-26 ) — 브라우저 기록이 바뀌면 떠 있는 모달을 모두 닫는다
//   ( 전에는 모달이 남은 채 뒤 화면만 바뀌었다 · 저장 안 한 입력도 닫힌다 — 이동이 먼저 )
const closeAllOnHistory = () => {
    if (modalStore.modals.length) modalStore.modals = [];
};

onMounted(() => {
    window.addEventListener('keydown', handleKeydown);
    window.addEventListener('popstate', closeAllOnHistory);
    window.addEventListener('resize', resetPos);
    offVisit = [router.on('before', guardVisit), router.on('navigate', dropOnMove)];
});

onUnmounted(() => {
    window.removeEventListener('keydown', handleKeydown);
    window.removeEventListener('popstate', closeAllOnHistory);
    window.removeEventListener('resize', resetPos);
    offVisit.forEach(off => off());
});
</script>

<style scoped>
    /* 위쪽 고정 : 가운데 정렬이면 탭을 바꿔 높이가 달라질 때 위쪽이 움직인다 → 위에서 일정 거리에 두고 아래로만 늘고 줄게
       화면보다 길면 모달 안에서 스크롤 */
    .modal-overlay {
        padding: 6vh 16px 0;   /* 좌우 16px : 화면이 모달보다 좁아도 가장자리에 붙지 않게 ( 11-27 ) */
    }
    .modal-overlay .modal-inner {
        max-height: 88vh;
    }

    /* 11-27 : 크기마다 100px 넓힘 ( 좁다는 의견 — sm 400 · md 600 · lg 800 · xl 1240 → ) · 화면이 좁으면 화면 폭까지 */
    .size-sm { max-width: 500px; }
    .size-md { max-width: 700px; }
    .size-lg { max-width: 900px; }
    .size-xl { max-width: 1340px; }
    /* 거의 전체 화면 ( LOT 추적 흐름도 등 — 높이 고정 · 안쪽이 나눠 쓴다 ) */
    .size-full { max-width: 96vw; height: 88vh; }

    .modal-overlay {
        animation: fadeIn 0.25s ease;
    }
    .modal-overlay .modal-inner {
        animation: slideUp 0.25s ease;
    }
    .modal-closing {
        opacity: 0;
        transition: opacity 0.25s ease;
    }

    /* 최소화 ( 12-07 ) : 크기는 그대로 두고 안 보이게만 — display:none 이면 안의 그리드가 폭 0 으로 다시 그려진다 */
    .modal-min, .modal-min :deep(*) {
        visibility: hidden !important;
        pointer-events: none !important;
        transition: none !important;   /* 단추의 transition-all 이 visibility 도 늦춰 제자리에 잠깐 남아 보였다 */
    }
    .modal-min { opacity: 0; }
    .modal-min, .modal-min .modal-inner {
        animation: none;   /* 다시 올릴 때 뜨는 움직임이 다시 나오게 */
    }

    /* 내려가는 중 : 뒤 화면은 바로 쓸 수 있게 */
    .modal-hiding {
        pointer-events: none;
        background: transparent;
        backdrop-filter: none;
    }
    /* 막대가 생길 때 두 번 반짝 — 내려간 자리가 눈에 띄게 ( 창이 닿는 0.26초 뒤 ) */
    .min-tab { animation: tabFlash 0.3s ease-in-out 0.26s 2; }

    @keyframes tabFlash {
        50% { background-color: theme('colors.blue.300'); }
    }
    @keyframes fadeIn {
        from { opacity: 0; }
        to { opacity: 1; }
    }
    @keyframes slideUp {
        from { opacity: 0; transform: translateY(15px); }
        to { opacity: 1; transform: translateY(0); }
    }
</style>
