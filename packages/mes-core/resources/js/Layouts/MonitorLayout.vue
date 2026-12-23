<!-- 모니터링 화면 레이아웃 ( 11-26 ) — 상단 · 좌측 프레임 없이 화면 전체 ( 현장 TV · 큰 모니터용 )
     - Pages/Monitor/… 화면은 app.js 가 이 레이아웃을 강제로 씌운다 ( 모니터링 하위 메뉴 전부 )
     - 머리 · 아래는 모든 모니터링 화면 공통 ( 고정 ) — 화면은 가운데만 그린다
         머리 : [☰] 모니터링 메뉴 이동 · 회사 · 화면 이름( 지금 메뉴 이름 ) · 날짜 / 시계( 1초 ) · [☀ / ☾] 밝게 · 어둡게
         아래 : 공지사항 ( 흐르는 글 )
     - [☰] 에 마우스를 올리면 모니터링 메뉴 목록 ( 같은 상위 메뉴의 화면들 · 주소 없는 메뉴는 「준비 중」 ) + [전체화면] · [나가기]
     - [⚙] ( 시스템 계정만 · ☰ 옆 ) : 장 넘김 시간( 초 ) — 시스템 설정 monitor.slide_sec · 모든 모니터링 화면 · 모든 TV 공통 ( 11-26 )
       장 넘김이 있는 판은 제목 줄 아래 얇은 진행 막대로 다음 장까지 남은 시간을 보여 준다 ( MonitorPanel · useSlideTimer )
     - 색은 CSS 변수( --m-… ) — .mon( 밝게 ) / .mon.dark( 어둡게 ) · 화면 · 공통 부품은 변수만 쓴다 · 차트 색은 monitorTheme.chartColors
     - 공지 = 기준정보관리 > 공지사항 ( 오늘 게시할 공지 · 흐름 시간 — 5분마다 다시 불러온다 · 11-27 )
     - 긴급 공지 ( 11-27 ) : 10초마다 확인 · 처음 보이면 10초 동안 화면 가운데 크게( 뒤 어둡게 · 테두리 깜빡 ) → 그 뒤 끝날 때까지 머리 아래 빨간 띠 · 소리 없음
       남은 시간은 보이지 않는다 ( 12-22 — 공지가 떠 있는 기간일 뿐 · 상황이 끝나는 시각으로 읽혀서 뺌 ) · 끝나거나 내리면 사라진다 ( 다음 확인 때 · 서버 기준 )
       띠 글이 칸보다 길면 ( 12-22 ) 아래 공지처럼 오른쪽 → 왼쪽으로 흐른다 · 빠르기 = 띠 폭을 약 10초에 지나가게( 글 길이에 맞춰 시간 ) · 짧으면 그대로 멈춰 있다 -->
<template>
    <div ref="monitorEl" class="mon" :class="{ dark: monitorDark }">
        <header v-if="expanded" class="mon-expanded-bar">
            <strong>{{ title }}</strong>
            <span role="status">전체화면이 제한되어 창 안에서 확대 중입니다.</span>
            <button ref="exitButton" type="button" aria-keyshortcuts="Escape" @click="toggleFull">확대 종료 <kbd>Esc</kbd></button>
        </header>
        <header v-show="!expanded" class="mon-head">
            <div class="mon-head-left">
                <!-- 모니터링 메뉴 이동 -->
                <div ref="navEl" class="mon-nav"
                     @pointerenter="$event.pointerType === 'mouse' && (navOpen = true)"
                     @pointerleave="$event.pointerType === 'mouse' && (navOpen = false)"
                     @focusout="$event.relatedTarget && !navEl.contains($event.relatedTarget) && (navOpen = false)"
                     @keydown.esc="closeNav">
                    <button ref="navButton" type="button" class="mon-nav-btn" aria-label="모니터링 메뉴"
                            aria-controls="monitor-menu" :aria-expanded="navOpen" @click="navOpen = true"><Bars3Icon /></button>
                    <div v-show="navOpen" id="monitor-menu" class="mon-nav-pop">
                        <div class="mon-nav-title">{{ group?.menu_name?.replace(/\s*\(.*\)\s*$/, '') || '모니터링' }}</div>
                        <template v-for="m in navItems" :key="m.menu_code">
                            <Link v-if="m.url_path" :href="m.url_path" class="mon-nav-item" :class="{ on: m.menu_code === page.props.menuCode }">{{ m.menu_name }}</Link>
                            <span v-else class="mon-nav-item off" title="아직 화면이 없습니다">{{ m.menu_name }} <small>준비 중</small></span>
                        </template>
                        <div class="mon-nav-foot">
                            <button type="button" :disabled="fullBusy" @click="toggleFull">{{ isFull ? '⤡ 전체화면 끝' : '⛶ 전체화면' }}</button>
                            <button type="button" @click="leave">← 나가기</button>
                        </div>
                    </div>
                </div>
                <!-- 장 넘김 시간 설정 ( 시스템 계정만 ) -->
                <div v-if="isSystem" ref="setEl" class="mon-set">
                    <button type="button" class="mon-nav-btn" :class="{ on: setOpen }" title="모니터링 설정" aria-label="모니터링 설정" @click="toggleSet">
                        <ClockIcon />
                    </button>
                    <div v-if="setOpen" class="mon-set-pop" @keydown.esc="setOpen = false">
                        <div class="ttl">자동 넘김 시간</div>
                        <div class="row">
                            <input ref="secEl" v-model="secInput" type="number" :min="MIN_SEC" :max="MAX_SEC" step="1" @keydown.enter.prevent="saveSec" />
                            <span>초</span>
                            <button type="button" :disabled="saving" @click="saveSec">{{ saving ? '저장 중' : '저장' }}</button>
                        </div>
                        <div class="hint" :class="{ err: setMsg.error, ok: setMsg.ok }">{{ setMsg.text || `${MIN_SEC} ~ ${MAX_SEC}초 · 모든 모니터링 화면에 적용` }}</div>
                    </div>
                </div>
                <!-- 자사정보관리 로고 · 상호 ( 11-27 · 로고가 없으면 칸을 뺀다 · 상호가 없으면 MES ) -->
                <img v-if="company.logo" :src="company.logo" class="mon-logo-img" alt="" />
                <span v-if="monitor?.time && !monitor.message" class="mon-updated">조회 {{ monitor.time }}</span>
            </div>
            <div class="mon-title">{{ title }}</div>
            <div class="mon-head-right">
                <div class="mon-clock">
                    <div class="mon-date">{{ clock.date }}</div>
                    <div class="mon-time">{{ clock.time }}</div>
                </div>
                <!-- 밝게 · 어둡게 -->
                <button type="button" class="mon-theme" :title="monitorDark ? '밝게' : '어둡게'" :aria-label="monitorDark ? '밝게' : '어둡게'" @click="toggleMonitorDark">
                    <SunIcon v-if="monitorDark" />
                    <MoonIcon v-else />
                </button>
            </div>
        </header>

        <!-- 긴급 공지 띠 ( 크게 보인 뒤 끝날 때까지 ) -->
        <div v-if="urgent && !urgentBig" class="mon-urgent-band">
            <span class="tag">⚠ 긴급</span>
            <span ref="bandTrack" class="txt" :class="{ flowing: bandFlow }">
                <span v-if="bandFlow" :key="`${urgent.content}|${bandSec}`" class="flow" :style="{ animationDuration: `${bandSec}s` }">{{ urgent.content }}</span>
                <template v-else>{{ urgent.content }}</template>
                <span ref="bandMeasure" class="measure" aria-hidden="true">{{ urgent.content }}</span>
            </span>
        </div>

        <div v-if="exitFailed" role="alert" class="mon-warning">Esc 키를 눌러 전체화면을 종료하세요.</div>
        <div v-if="monitor?.warning && !monitor.message" role="status" class="mon-warning">{{ monitor.warning }}</div>
        <main class="mon-body">
            <slot />
            <div v-if="monitor?.message" role="status" class="mon-message">{{ monitor.message }}</div>
        </main>

        <!-- 긴급 공지 크게 ( 처음 10초 ) -->
        <div v-if="urgent && urgentBig" class="mon-urgent-cover">
            <div class="mon-urgent-box">
                <div class="head"><span>⚠ 긴급 공지</span><span class="time">{{ urgent.start }} ~ {{ urgent.end }}</span></div>
                <div class="body">{{ urgent.content }}</div>
            </div>
        </div>

        <footer v-show="!expanded" class="mon-foot">
            <div class="mon-notice-label">공지사항</div>
            <div class="mon-notice-track">
                <div v-if="notices.length" :key="marqueeKey" class="mon-notice-text" :style="{ animationDuration: `${marqueeSec}s` }">
                    <span v-for="(n, i) in notices" :key="i">◆ {{ n }}</span>
                </div>
            </div>
        </footer>
    </div>
</template>

<script setup>
import { ref, reactive, computed, watch, nextTick, onMounted, onBeforeUnmount, provide } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { route } from 'ziggy-js';
import { ClockIcon, Bars3Icon, SunIcon, MoonIcon } from '@heroicons/vue/24/outline';
import { useMonitorFullscreen } from '@core/Components/Monitor/useMonitorFullscreen';
import { monitorStatusKey } from '@core/Components/Monitor/useMonitorData';
import { monitorDark, toggleMonitorDark } from '@core/Components/Monitor/monitorTheme';
import { slideSec, loadMonitorSettings, saveSlideSec } from '@core/Components/Monitor/monitorSettings';
import { loadMonitorNotices, NOTICE_DEFAULT_SEC, loadUrgent, URGENT_POLL_MS, URGENT_BIG_MS, loadNoticeStamp, STAMP_POLL_MS } from '@core/Components/Monitor/monitorNotice';

const page = usePage();
const company = computed(() => page.props.company ?? {});   // 자사정보관리 상호 · 로고 ( 11-27 )
const monitor = ref(null);
provide(monitorStatusKey, monitor);

// ---- 메뉴 : 지금 화면이 속한 상위 메뉴( 모니터링 )의 하위 화면들 ----
const findPath = (items, code, trail = []) => {
    for (const m of items ?? []) {
        if (m.menu_code === code) return [...trail, m];
        const hit = findPath(m.children, code, [...trail, m]);
        if (hit) return hit;
    }
    return null;
};
const path  = computed(() => findPath(page.props.userMenu, page.props.menuCode) ?? findPath(page.props.adminMenu, page.props.menuCode) ?? []);
const group = computed(() => path.value.length > 1 ? path.value[path.value.length - 2] : null);
const flat  = (items) => (items ?? []).flatMap(m => m.children?.length ? flat(m.children) : [m]);
const navItems = computed(() => flat(group.value?.children));
const title = computed(() => path.value[path.value.length - 1]?.menu_name ?? '모니터링');

// ---- 장 넘김 시간 ( 시스템 계정만 바꾼다 ) ----
const MIN_SEC = 3, MAX_SEC = 600;
const isSystem = computed(() => page.props.auth?.user?.user_level === 0);
const setOpen  = ref(false);
const setEl    = ref(null);
const secEl    = ref(null);
const secInput = ref('');
const saving   = ref(false);
const setMsg   = reactive({ text: '', error: false, ok: false });
function toggleSet() {
    setOpen.value = !setOpen.value;
    if (setOpen.value) {
        secInput.value = String(slideSec.value);
        Object.assign(setMsg, { text: '', error: false, ok: false });
        setTimeout(() => secEl.value?.select(), 0);
    }
}
async function saveSec() {
    const n = Number(secInput.value);
    if (!Number.isInteger(n) || n < MIN_SEC || n > MAX_SEC) {
        Object.assign(setMsg, { text: `${MIN_SEC} ~ ${MAX_SEC} 사이 정수로 넣으세요.`, error: true, ok: false });
        return;
    }
    saving.value = true;
    try {
        await saveSlideSec(n);
        Object.assign(setMsg, { text: `${slideSec.value}초로 저장했습니다.`, error: false, ok: true });
        setTimeout(() => { setOpen.value = false; }, 900);
    } catch (e) {
        Object.assign(setMsg, { text: e.response?.data?.errors?.slide_sec?.[0] || e.response?.data?.message || '저장하지 못했습니다.', error: true, ok: false });
    } finally {
        saving.value = false;
    }
}
const navOpen = ref(false);
const navEl = ref(null);
const navButton = ref(null);
function closeNav() {
    navOpen.value = false;
    navButton.value?.focus();
}
function onDocClick(e) {
    if (!navEl.value?.contains(e.target)) navOpen.value = false;
    if (!setEl.value?.contains(e.target)) setOpen.value = false;
}

// ---- 시계 ----
const clock = reactive({ date: '', time: '' });
const pad = (n) => String(n).padStart(2, '0');
const WEEK = ['일', '월', '화', '수', '목', '금', '토'];
function tick() {
    const n = new Date();
    clock.date = `${n.getFullYear()}년 ${pad(n.getMonth() + 1)}월 ${pad(n.getDate())}일 ( ${WEEK[n.getDay()]} )`;
    clock.time = `${pad(n.getHours())}:${pad(n.getMinutes())}:${pad(n.getSeconds())}`;
    nowMs.value = n.getTime();   // 긴급 공지 크게 → 띠 ( 11-27 )
}

// ---- 공지 ( 글 길이에 맞춰 속도 ) ----
// 공지 ( 11-27 · 기준정보관리 > 공지사항 ) — 흐름 시간을 비워 두면 45초 · 글 · 시간이 바뀌면 처음부터 다시 흐른다
const NOTICE_REFRESH_MS = 5 * 60 * 1000;
const notices   = ref([]);
const noticeSec = ref(null);
const marqueeSec = computed(() => noticeSec.value || NOTICE_DEFAULT_SEC);
const marqueeKey = computed(() => `${marqueeSec.value}|${notices.value.join('|')}`);
async function refreshNotices() {
    try {
        const r = await loadMonitorNotices();
        if (r.notices.join('|') !== notices.value.join('|')) notices.value = r.notices;
        noticeSec.value = r.sec;
    } catch (e) { /* 못 불러오면 그대로 */ }
}
let noticeTimer = null;

// ---- 긴급 공지 ( 11-27 ) ----
const urgent    = ref(null);    // { notice_idx, content, start, end, total_sec, remain_sec }
const nowMs     = ref(Date.now());
const bigUntil  = ref(0);       // 크게 보일 끝 시각( ms )
let   bigShownId = null;        // 크게 보인 공지 ( 같은 공지는 한 번만 크게 )
const urgentBig  = computed(() => nowMs.value < bigUntil.value);
async function refreshUrgent() {
    try {
        const u = await loadUrgent();
        urgent.value = u;
        if (u && u.notice_idx !== bigShownId) {   // 새 긴급 공지 — 크게
            bigShownId = u.notice_idx;
            bigUntil.value = Date.now() + URGENT_BIG_MS;
        }
        if (!u) bigUntil.value = 0;
        // 끝나는 때 다시 ( 12-22 · 도장은 시간이 다 돼 끝날 때는 바뀌지 않는다 )
        clearTimeout(urgentEndTimer);
        if (u) urgentEndTimer = setTimeout(refreshUrgent, (u.remain_sec + 1) * 1000);
    } catch (e) { /* 못 불러오면 그대로 */ }
}
let urgentTimer = null;
let urgentEndTimer = null;
// 공지 도장 ( 12-22 ) — 바뀌면 긴급 · 아래 공지를 바로 새로 ( 처음 본 도장은 적어 두기만 )
let noticeStamp = '';
let stampTimer = null;
async function checkNoticeStamp() {
    try {
        const s = await loadNoticeStamp();
        if (noticeStamp && s && s !== noticeStamp) { refreshUrgent(); refreshNotices(); }
        if (s) noticeStamp = s;
    } catch (e) { /* 다음에 */ }
}
// 띠 글이 넘치면 흐르게 ( 12-22 ) — 숨긴 사본( measure )의 폭과 칸 폭을 견준다 · 칸 크기 · 글 · 크게 → 띠 가 바뀌면 다시
const BAND_CROSS_SEC = 10;   // 띠 폭 하나를 지나가는 시간
const bandTrack   = ref(null);
const bandMeasure = ref(null);
const bandFlow    = ref(false);
const bandSec     = ref(BAND_CROSS_SEC);
function measureBand() {
    const t = bandTrack.value, m = bandMeasure.value;
    if (!t || !m) { bandFlow.value = false; return; }
    const tw = t.clientWidth, mw = m.offsetWidth;
    bandFlow.value = tw > 0 && mw > tw + 1;
    bandSec.value = tw > 0 ? Math.round(BAND_CROSS_SEC * (1 + mw / tw)) : BAND_CROSS_SEC;   // 글 길이만큼 길게 — 빠르기는 늘 같다
}
let bandRo = null;
watch(() => [urgent.value?.content, urgentBig.value], () => nextTick(() => {
    bandRo?.disconnect();
    if (bandTrack.value) { bandRo ??= new ResizeObserver(measureBand); bandRo.observe(bandTrack.value); }
    measureBand();
}));

// ---- 전체화면 · 나가기 ----
const monitorEl = ref(null);
const exitButton = ref(null);
const { active: isFull, expanded, busy: fullBusy, exitFailed, toggle } = useMonitorFullscreen(monitorEl);
async function toggleFull() {
    navOpen.value = false;
    await toggle();
    nextTick(() => (expanded.value ? exitButton : navButton).value?.focus());
}
async function leave() {
    if (isFull.value) await toggleFull();
    router.visit(route('user.dashboard'));   // 늘 대시보드로 ( 11-26 — 뒤로 가기면 모니터링 화면끼리 오갔다 )
}
watch(() => page.props.menuCode, () => {
    navOpen.value = false;
    expanded.value = false;
});

let timer = null;
onMounted(() => {
    tick();
    timer = setInterval(tick, 1000);
    document.addEventListener('pointerdown', onDocClick);
    loadMonitorSettings();
    refreshNotices();
    noticeTimer = setInterval(refreshNotices, NOTICE_REFRESH_MS);
    refreshUrgent();
    urgentTimer = setInterval(refreshUrgent, URGENT_POLL_MS);
    checkNoticeStamp();
    stampTimer = setInterval(checkNoticeStamp, STAMP_POLL_MS);
});
onBeforeUnmount(() => {
    clearInterval(timer);
    clearInterval(noticeTimer);
    clearInterval(urgentTimer);
    clearInterval(stampTimer);
    clearTimeout(urgentEndTimer);
    bandRo?.disconnect();
    document.removeEventListener('pointerdown', onDocClick);
});
</script>

<style scoped>
/* 색 ( 밝게 ) — 화면 · 공통 부품이 그대로 물려받는다 */
.mon {
    --m-bg: #eef2f7; --m-surface: #ffffff; --m-surface-2: #f8fafc; --m-border: #e2e8f0; --m-border-soft: #edf1f6;
    --m-text: #1e293b; --m-text-2: #334155; --m-sub: #64748b; --m-mute: #94a3b8;
    --m-accent: #2563eb; --m-accent-soft: #e8f0fe; --m-bar: #5b9cf0; --m-th: #f1f5f9;
    --m-on: #34c38f; --m-on-text: #1f9d6f; --m-on-soft: #e6f7f0;
    --m-off: #f07a86; --m-off-text: #d9535f; --m-off-soft: #fdecee; --m-off-card: #fdf7f8; --m-off-border: #f6dde1;
    --m-notice: #b7791f; --m-notice-soft: #fdf4e3; --m-notice-border: #f4dcaa;
    --m-shadow: 0 1px 4px rgba(15, 23, 42, 0.04); --m-head-shadow: 0 2px 10px rgba(15, 23, 42, 0.04);
    --m-heat: #2f7be0; --m-heat-0: #e9f1fc; --m-heat-idle: #f1f3f6; --m-heat-stop: #fbe3e6; --m-heat-text: #ffffff;   /* 히트맵 ( 설비별 가동률 ) */
    --m-now: #f59e0b; --m-now-text: #ffffff;   /* 지금 시각 표시 — 칸 색( 파랑 )과 구분되게 주황 */
    --m-idle: #94a3b8; --m-idle-soft: #eef1f5; --m-maint: #8b7cf0; --m-maint-soft: #efecfd;   /* 설비 상태 : 대기 · 점검 */
    --m-off-fill: #e25563;   /* 정지 설비 카드 바탕 ( 꽉 채움 · 흰 글씨 — 12-15 ) */
}
/* 색 ( 어둡게 ) — 진한 남색 바탕 · 강조는 조금 밝게 */
.mon.dark {
    --m-bg: #0f1726; --m-surface: #182235; --m-surface-2: #1e2a40; --m-border: #2a3850; --m-border-soft: #26344b;
    --m-text: #e7edf6; --m-text-2: #cbd5e1; --m-sub: #9aa8bc; --m-mute: #6b7a90;
    --m-accent: #7cb3ff; --m-accent-soft: #1f3354; --m-bar: #7cb3ff; --m-th: #22304a;
    --m-on: #3dd598; --m-on-text: #5ee0a8; --m-on-soft: rgba(61, 213, 152, 0.14);
    --m-off: #f58b96; --m-off-text: #ff9aa5; --m-off-soft: rgba(245, 139, 150, 0.15); --m-off-card: #2a2233; --m-off-border: #4a3040;
    --m-notice: #f6c76b; --m-notice-soft: rgba(246, 199, 107, 0.12); --m-notice-border: #6b5426;
    --m-shadow: 0 1px 6px rgba(0, 0, 0, 0.25); --m-head-shadow: 0 2px 12px rgba(0, 0, 0, 0.3);
    --m-heat: #5e9dff; --m-heat-0: #1d2b45; --m-heat-idle: #1a2232; --m-heat-stop: rgba(245, 139, 150, 0.22); --m-heat-text: #0b1322;
    --m-now: #fbbf24; --m-now-text: #1a1406;
    --m-idle: #7d8aa0; --m-idle-soft: rgba(148, 163, 184, 0.14); --m-maint: #b4a7ff; --m-maint-soft: rgba(180, 167, 255, 0.16);
    --m-off-fill: #c94a58;
}
.mon { position: fixed; inset: 0; display: flex; flex-direction: column; overflow: hidden; background: var(--m-bg); color: var(--m-text-2); font-family: 'Noto Sans KR', 'Malgun Gothic', sans-serif; transition: background 0.3s, color 0.3s; }

/* 머리 */
/* 긴급 공지 ( 11-27 ) — 띠 : 머리 아래 · 크게 : 화면 덮기( 뒤 어둡게 · 테두리 깜빡 3번 ) */
.mon-urgent-band { flex: none; display: flex; align-items: center; gap: 1.4vw; padding: 0.9vh 1.6vw; background: #dc2626; color: #fff; font-weight: 700; position: relative; z-index: 15; box-shadow: 0 2px 10px rgba(220, 38, 38, 0.35); }
.mon-urgent-band .tag { flex: none; font-size: 2vh; letter-spacing: 0.15em; padding: 0.3vh 1vh; border-radius: 6px; background: rgba(255, 255, 255, 0.2); }
.mon-urgent-band .txt { flex: 1; min-width: 0; font-size: 2.6vh; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; position: relative; }
.mon-urgent-band .txt.flowing { text-overflow: clip; }   /* 흐르는 글이 「…」 로 바뀌지 않게 */
.mon-urgent-band .txt .flow { display: inline-block; padding-left: 100%; animation: mon-marquee 20s linear infinite; }   /* 넘칠 때 ( 12-22 · 아래 공지와 같은 흐름 ) */
.mon-urgent-band .txt .measure { position: absolute; left: 0; top: 0; visibility: hidden; pointer-events: none; white-space: nowrap; }
.mon-urgent-cover { position: absolute; inset: 0; z-index: 100; display: flex; align-items: center; justify-content: center; background: rgba(15, 23, 42, 0.62); }
.mon-urgent-box { width: min(80vw, 1400px); background: #fff; color: #111827; border: 0.8vh solid #dc2626; border-radius: 2vh; box-shadow: 0 2vh 6vh rgba(0, 0, 0, 0.4); animation: mon-urgent-blink 0.7s ease-in-out 3; overflow: hidden; }
.mon-urgent-box .head { display: flex; align-items: center; justify-content: space-between; padding: 1.6vh 2.4vw; background: #dc2626; color: #fff; font-size: 3vh; font-weight: 800; letter-spacing: 0.1em; }
.mon-urgent-box .head .time { font-size: 2.2vh; font-weight: 600; letter-spacing: 0; opacity: 0.9; font-variant-numeric: tabular-nums; }
.mon-urgent-box .body { padding: 5vh 3vw; font-size: 6vh; font-weight: 800; line-height: 1.35; text-align: center; word-break: keep-all; }
@keyframes mon-urgent-blink { 0%, 100% { border-color: #dc2626; } 50% { border-color: #fecaca; } }

.mon-head { flex: 0 0 9vh; display: grid; grid-template-columns: 1fr auto 1fr; align-items: center; padding: 0 1.4vw 0 1.2vw; background: var(--m-surface); border-bottom: 1px solid var(--m-border); box-shadow: var(--m-head-shadow); position: relative; z-index: 20; transition: background 0.3s, border-color 0.3s; }
.mon-head-left { display: flex; align-items: center; gap: 1vw; min-width: 0; }
.mon-logo-img { flex: none; height: 5.4vh; max-width: 16vh; object-fit: contain; }
.mon-company { font-size: 2.3vh; font-weight: 700; letter-spacing: 0.08em; color: var(--m-text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.mon-title { font-size: 4vh; font-weight: 800; letter-spacing: 0.5em; padding-left: 0.5em; color: var(--m-text); white-space: nowrap; }
.mon-head-right { display: flex; align-items: center; justify-content: flex-end; gap: 1.6vh; }
.mon-clock { display: flex; flex-direction: column; align-items: flex-end; gap: 0.3vh; }
.mon-date { font-size: 1.8vh; font-weight: 600; color: var(--m-sub); }
.mon-time { font-size: 3vh; font-weight: 800; color: var(--m-accent); letter-spacing: 0.06em; font-variant-numeric: tabular-nums; }
.mon-theme { flex: none; width: 4.4vh; height: 4.4vh; border-radius: 50%; display: flex; align-items: center; justify-content: center; color: var(--m-sub); background: var(--m-surface-2); border: 1px solid var(--m-border); cursor: pointer; transition: color 0.2s, background 0.2s, transform 0.3s; }
.mon-theme:hover { color: var(--m-accent); transform: rotate(-15deg); }
.mon-theme :deep(svg) { width: 2.3vh; height: 2.3vh; }
.mon.dark .mon-theme { color: #f6c76b; }

/* 브라우저 전체화면이 제한된 경우. 도면과 긴급 공지를 가리지 않도록 한 줄을 따로 쓴다. */
.mon-expanded-bar { flex: none; display: flex; align-items: center; gap: 1vw; padding: 4px 1.2vw; background: var(--m-surface); border-bottom: 1px solid var(--m-border); font-size: 13px; position: relative; z-index: 110; }
.mon-expanded-bar strong { white-space: nowrap; }
.mon-expanded-bar span { color: var(--m-sub); word-break: keep-all; }
.mon-expanded-bar button { flex: none; margin-left: auto; padding: 5px 12px; border: 1px solid var(--m-accent); border-radius: 6px; background: var(--m-accent-soft); color: var(--m-accent); font-weight: 700; cursor: pointer; }
.mon-expanded-bar kbd { margin-left: 4px; font-size: 11px; }
@media (max-width: 600px) {
    .mon-expanded-bar strong, .mon-expanded-bar kbd { display: none; }
    .mon-expanded-bar { font-size: 12px; }
}

/* 모니터링 메뉴 이동 */
.mon-nav { position: relative; flex: none; display: flex; }
/* ☰ · 시계 단추 — 같은 크기 상자 · 아이콘 가운데 ( 글자 기준선 차이로 어긋나지 않게 flex ) */
.mon-nav-btn { display: flex; align-items: center; justify-content: center; padding: 0; width: 4.2vh; height: 4.2vh; border-radius: 1vh; line-height: 0; color: var(--m-sub); background: var(--m-surface-2); border: 1px solid var(--m-border); cursor: pointer; transition: color 0.15s, background 0.15s; }
.mon-nav-btn :deep(svg) { width: 2.3vh; height: 2.3vh; flex: none; }
.mon-nav:hover .mon-nav-btn { color: var(--m-accent); background: var(--m-accent-soft); }
.mon-nav-pop { position: absolute; top: 100%; left: 0; padding-top: 0.8vh; min-width: 230px; max-height: 91vh; overflow-y: auto; }
.mon-nav-pop > * { display: block; }
.mon-nav-title { padding: 10px 14px 6px; font-size: 12px; font-weight: 700; color: var(--m-mute); background: var(--m-surface); border: 1px solid var(--m-border); border-bottom: 0; border-radius: 10px 10px 0 0; }
.mon-nav-item { padding: 9px 14px; font-size: 15px; font-weight: 600; color: var(--m-text-2); background: var(--m-surface); border-left: 1px solid var(--m-border); border-right: 1px solid var(--m-border); text-decoration: none; }
.mon-nav-item:hover { background: var(--m-accent-soft); color: var(--m-accent); }
.mon-nav-item.on { color: var(--m-accent); background: var(--m-accent-soft); box-shadow: inset 3px 0 0 var(--m-bar); }
.mon-nav-item.off { color: var(--m-mute); cursor: default; }
.mon-nav-item.off:hover { background: var(--m-surface); color: var(--m-mute); }
.mon-nav-item small { font-size: 11px; font-weight: 500; margin-left: 4px; }
.mon-nav-foot { display: flex !important; gap: 6px; padding: 8px 10px 10px; background: var(--m-surface); border: 1px solid var(--m-border); border-top: 1px solid var(--m-border-soft); border-radius: 0 0 10px 10px; box-shadow: 0 10px 24px rgba(15, 23, 42, 0.12); }
.mon-nav-foot button { flex: 1; padding: 6px 8px; border-radius: 7px; font-size: 13px; font-weight: 600; color: var(--m-text-2); background: var(--m-surface-2); border: 1px solid var(--m-border); cursor: pointer; white-space: nowrap; }
.mon-nav-foot button:hover { color: var(--m-accent); }

/* 장 넘김 시간 설정 ( 시스템 계정 ) */
.mon-set { position: relative; flex: none; display: flex; }
.mon-nav-btn.on { color: var(--m-accent); background: var(--m-accent-soft); }
.mon-set-pop { position: absolute; top: calc(100% + 0.8vh); left: 0; z-index: 30; width: 260px; padding: 12px 14px; border-radius: 10px; background: var(--m-surface); border: 1px solid var(--m-border); box-shadow: 0 10px 24px rgba(15, 23, 42, 0.14); }
.mon-set-pop .ttl { font-size: 13px; font-weight: 700; color: var(--m-text); margin-bottom: 8px; }
.mon-set-pop .row { display: flex; align-items: center; gap: 6px; }
.mon-set-pop input { width: 90px; height: 32px; padding: 0 8px; border-radius: 7px; border: 1px solid var(--m-border); background: var(--m-surface-2); color: var(--m-text); font-size: 15px; font-weight: 700; text-align: right; outline: none; }
.mon-set-pop input:focus { border-color: var(--m-accent); }
.mon-set-pop .row span { font-size: 13px; color: var(--m-sub); }
.mon-set-pop .row button { margin-left: auto; height: 32px; padding: 0 14px; border-radius: 7px; border: 0; font-size: 13px; font-weight: 700; color: #fff; background: var(--m-accent); cursor: pointer; }
.mon.dark .mon-set-pop .row button { color: var(--m-surface); }
.mon-set-pop .row button:disabled { opacity: 0.6; cursor: default; }
.mon-set-pop .hint { margin-top: 8px; font-size: 12px; color: var(--m-mute); }
.mon-set-pop .hint.err { color: var(--m-off-text); }
.mon-set-pop .hint.ok { color: var(--m-on-text); }

/* 가운데 ( 화면마다 ) */
.mon-body { flex: 1 1 0; min-height: 0; position: relative; }
.mon-updated { font-size: 1.4vh; font-variant-numeric: tabular-nums; color: var(--m-sub); white-space: nowrap; }
.mon-message { position: absolute; inset: 0; z-index: 10; background: var(--m-bg); color: var(--m-sub); display: grid; place-content: center; text-align: center; font-size: 2.2vh; }
.mon-warning { flex: none; padding: 0.55vh 1.4vw; background: var(--m-off-soft); color: var(--m-off-text); font-weight: 600; font-size: 1.5vh; text-align: center; }

/* 아래 : 공지 */
.mon-foot { flex: 0 0 7vh; display: flex; align-items: center; gap: 1.6vw; padding: 0 2.2vw; background: var(--m-surface); border-top: 1px solid var(--m-border); overflow: hidden; transition: background 0.3s, border-color 0.3s; }
.mon-notice-label { flex: none; font-size: 1.9vh; font-weight: 800; letter-spacing: 0.3em; padding: 0.7vh 1.6vh 0.7vh 1.9vh; border-radius: 99px; color: var(--m-notice); background: var(--m-notice-soft); border: 1px solid var(--m-notice-border); }
.mon-notice-track { flex: 1; min-width: 0; overflow: hidden; white-space: nowrap; }
.mon-notice-text { display: inline-block; padding-left: 100%; font-size: 2.3vh; font-weight: 600; color: var(--m-text-2); animation: mon-marquee 30s linear infinite; }
.mon-notice-text span { margin-right: 4vw; }
@keyframes mon-marquee { from { transform: translateX(0); } to { transform: translateX(-100%); } }
</style>

<!-- 설비 상태 카드 ( 공통 · 12-15 ) — 「정상은 차분하게 · 이상만 크게」
     - 쓰는 법 : 카드에 class="m-card run | idle | stop" · 상태 글자에 class="m-card-st" ( 앞에 점이 붙는다 )
     - 색만 정한다 ( 크기 · 배치는 화면마다 ) — 글자 색은 아래 변수를 쓴다
         --card-name 이름 · --card-st 상태 글자 · --card-val 값( 가동률 · 지난 시간 ) · --card-text 보조 글 · --card-mute 흐린 글
     - 가동 : 차분한 바탕 + 초록 점 / 대기 : 회색 점선 / 정지 : 카드 전체를 빨강으로 채우고 흰 글씨 · 점 깜빡 · 테두리 맥박
     - 가동 바탕 · 점 크기 · 테두리 굵기 · 맥박 굵기는 --card-bg · --card-dot · --card-bw · --card-pulse 로 화면에서 바꾼다 -->
<style>
.mon .m-card { --c: var(--m-on); --card-name: var(--m-text); --card-st: var(--m-on-text); --card-val: var(--m-on-text); --card-text: var(--m-text-2); --card-mute: var(--m-mute);
    background: var(--card-bg, var(--m-surface-2)); border: var(--card-bw, 1px) solid var(--m-border); transition: background 0.3s, border-color 0.3s; }
.mon .m-card.idle { --c: var(--m-idle); --card-name: var(--m-sub); --card-st: var(--m-sub); --card-val: var(--m-sub);
    background: var(--m-idle-soft); border-style: dashed; border-color: color-mix(in srgb, var(--m-idle) 60%, transparent); }
.mon .m-card.unknown { --c: var(--m-sub); --card-st: var(--m-sub); --card-val: var(--m-text); border-style: dashed; border-color: var(--m-mute); background: var(--m-surface-2); }
.mon .m-card.stop { --c: #ffffff; --card-name: #ffffff; --card-st: #ffffff; --card-val: #ffffff; --card-text: rgba(255, 255, 255, 0.92); --card-mute: rgba(255, 255, 255, 0.8);
    background: var(--m-off-fill); border-color: var(--m-off-fill); animation: m-card-alert 2s ease-in-out infinite; }
.mon .m-card-st::before { content: ''; display: inline-block; width: var(--card-dot, 1.1vh); height: var(--card-dot, 1.1vh); margin-right: 0.45em; border-radius: 50%; background: var(--c); vertical-align: 0.05em; }
.mon .m-card.run .m-card-st::before { box-shadow: 0 0 0 calc(var(--card-dot, 1.1vh) * 0.3) color-mix(in srgb, var(--m-on) 25%, transparent); }
.mon .m-card.stop .m-card-st::before { animation: m-card-blink 1.2s steps(1) infinite; }
@keyframes m-card-alert { 50% { box-shadow: 0 0 0 var(--card-pulse, 0.45vh) color-mix(in srgb, var(--m-off) 40%, transparent); } }
@keyframes m-card-blink { 50% { opacity: 0.3; } }
@media (prefers-reduced-motion: reduce) { .mon .m-card, .mon .m-card-st::before { animation: none; } }
</style>
