<!-- 설비별 가동률 ( 모니터링 12002 ) · SKFI가 상태를 수집한 시간 중 가동한 비율 -->
<template>
    <div class="er">
        <MonitorPanel title="설비별 시간별 가동률" :slide-on="pages > 1" :slide-cycle="cycle">
            <template #sub>{{ data.equipments.length }}대</template>
            <template #right>
                <span v-if="view === 'heat'" class="er-legend">
                    <i class="missing">–</i>미수집
                    <i class="future"></i>예정
                    <b class="lo">0%</b><span class="bar"></span><b>100%</b>
                </span>
                <span v-if="pages > 1" class="er-pager">
                    <i v-for="p in pages" :key="p" :class="{ on: p - 1 === pageNo }"></i>
                    <b>{{ pageNo + 1 }} / {{ pages }}</b>
                    <MonitorPageArrows @step="step" />
                </span>
                <!-- 보기 바꾸기 -->
                <span class="er-toggle" role="group" aria-label="보기">
                    <button type="button" :class="{ on: view === 'chart' }" @click="setView('chart')">차트</button>
                    <button type="button" :class="{ on: view === 'heat' }" @click="setView('heat')">히트맵</button>
                </span>
            </template>

            <!-- 히트맵 -->
            <div v-if="view === 'heat'" class="er-map" :style="colStyle">
                <!-- 시간 머리줄 ( 장이 넘어가도 그대로 ) -->
                <div class="er-row er-head">
                    <div class="er-name">설비</div>
                    <div v-for="h in 24" :key="h" class="er-h" :class="{ now: h - 1 === nowH }">{{ pad(h - 1) }}</div>
                    <div class="er-avg" title="오늘 수집된 시간 중 가동한 비율">오늘</div>
                </div>
                <div ref="stage" class="er-stage" :class="{ back }">
                    <Transition name="er-slide">
                        <div :key="`h${pageNo}`" class="er-rows" :style="rowStyle">
                            <div v-for="e in pageItems" :key="e.id" class="er-row">
                                <div class="er-name" :title="e.name">{{ e.name }}</div>
                                <div v-for="(v, h) in e.hourly" :key="h" class="er-cell" :class="cellClass(v, h)" :style="cellStyle(v)"
                                    :title="`${e.name} ${pad(h)}시 · ${h > nowH ? '예정' : v == null ? '미수집' : v + '%'}`">{{ h > nowH ? '' : v ?? '–' }}</div>
                                <div class="er-avg"><b>{{ e.rate ?? '–' }}</b><small v-if="e.rate != null">%</small></div>
                            </div>
                        </div>
                    </Transition>
                </div>
            </div>

            <!-- 차트 -->
            <div v-else class="er-chart-stage" :class="{ back }">
                <Transition name="er-side">
                    <div :key="`c${pageNo}-${chartKey}`" class="er-chart">
                        <Line :data="lineData" :options="lineOptions" dataset-id-key="id" />
                        <p v-if="pageItems.length && !hasReadings" class="er-empty">오늘 수집된 가동 이력이 없습니다.</p>
                    </div>
                </Transition>
            </div>
        </MonitorPanel>

        <MonitorPlanPanel :plans="data.plans" />
    </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue';
import { Line } from 'vue-chartjs';
import { Chart as ChartJS, LineElement, PointElement, CategoryScale, LinearScale, Tooltip, Legend } from 'chart.js';
import MonitorPanel from '@core/Components/Monitor/MonitorPanel.vue';
import MonitorPageArrows from '@core/Components/Monitor/MonitorPageArrows.vue';
import MonitorPlanPanel from '@core/Components/Monitor/MonitorPlanPanel.vue';
import { useMonitorData } from '@core/Components/Monitor/useMonitorData';
import { chartColors, monitorDark } from '@core/Components/Monitor/monitorTheme';
import { useSlideTimer } from '@core/Components/Monitor/monitorSettings';

ChartJS.register(LineElement, PointElement, CategoryScale, LinearScale, Tooltip, Legend);

const CHART_PER = 8;          // 차트 한 장에 설비 수 ( 넘으면 선이 겹친다 )
const VIEW_KEY = 'mes:monitor:rateView';

const data = useMonitorData('rate');
const nowH = computed(() => Math.floor(data.nowMinute / 60));
const pad = (n) => String(n).padStart(2, '0');

// ---- 보기 ( 히트맵 / 차트 · 이 브라우저에 기억 ) ----
const readView = () => { try { return localStorage.getItem(VIEW_KEY) === 'chart' ? 'chart' : 'heat'; } catch (e) { return 'heat'; } };
const view = ref(readView());
function setView(v) {
    if (view.value === v) return;
    view.value = v;
    restart();   // 처음 장부터 · 진행 막대도 처음부터
    try { localStorage.setItem(VIEW_KEY, v); } catch (e) { /* 이번만 */ }
}

// ---- 히트맵 칸 ----
const cellClass = (v, h) => ({
    future: h > nowH.value, missing: h <= nowH.value && v == null,
    strong: v >= 55, now: h === nowH.value,
});
const cellStyle = (v) => v == null ? null : { background: `color-mix(in srgb, var(--m-heat) ${Math.round(12 + v * 0.88)}%, var(--m-heat-0))` };

// ---- 한 장 수 : 히트맵 = 판 높이 ÷ 줄 최소 높이 / 차트 = 8대 — 넘치면 장 수만큼 고르게 ----
const stage = ref(null);
const boxH  = ref(0);
const vh = () => window.innerHeight / 100;
const PAD_Y = 6;   // 히트맵 위아래 여백 px ( 지금 시각 테두리 · 칸 테두리가 잘리지 않게 )
const even = (n, max) => n <= max ? n : Math.ceil(n / Math.ceil(n / max));
const per = computed(() => {
    const n = data.equipments.length;
    if (!n) return 1;
    if (view.value === 'chart') return even(n, CHART_PER);
    if (!boxH.value) return n;
    return even(n, Math.max(1, Math.floor((boxH.value - PAD_Y * 2) / (3.3 * vh()))));   // 줄이 이보다 낮으면 글자가 겹친다
});
// 줄 높이 : 판을 채우되 너무 커지지 않게 ( 설비가 적을 때 )
const rowStyle = computed(() => {
    const free = (boxH.value - PAD_Y * 2) / per.value;
    return { gridTemplateRows: `repeat(${per.value}, minmax(0, ${free > 7 * vh() ? `${7 * vh()}px` : '1fr'}))`, padding: `${PAD_Y}px 3px` };
});
const colStyle = { '--er-cols': '17vh repeat(24, minmax(0, 1fr)) 7.5vh' };

const pages  = computed(() => Math.max(1, Math.ceil(data.equipments.length / per.value)));
const { pageNo, cycle, restart, step, back } = useSlideTimer(pages);   // 시스템 설정 초마다 ( 진행 막대 cycle )
const pageItems = computed(() => data.equipments.slice(pageNo.value * per.value, (pageNo.value + 1) * per.value));
const hasReadings = computed(() => pageItems.value.some(e => e.hourly.some(v => v != null)));

// ---- 차트 ----
const HOURS = Array.from({ length: 24 }, (_, h) => `${pad(h)}시`);
const winH = ref(window.innerHeight);
const onResize = () => { winH.value = window.innerHeight; };
const fontPx = computed(() => Math.max(12, Math.round(winH.value * 0.014)));
const chartKey = computed(() => `${monitorDark.value ? 'd' : 'l'}${fontPx.value}`);   // 색 · 크기가 바뀌면 새로 그린다
const lineData = computed(() => {
    const c = chartColors.value;
    return {
        labels: HOURS,
        datasets: pageItems.value.map((e, i) => {
            const color = c.series[i % c.series.length];
            return {
                id: e.id, label: e.name, data: e.hourly.slice(), borderColor: color, backgroundColor: color,
                borderWidth: 3, tension: 0.35, fill: false, spanGaps: false,
                pointRadius: 3, pointHoverRadius: 6, pointBackgroundColor: color, pointBorderColor: c.point, pointBorderWidth: 2,
            };
        }),
    };
});
const lineOptions = computed(() => {
    const c = chartColors.value;
    const f = fontPx.value;
    return {
        responsive: true, maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        layout: { padding: { top: 4, right: 8 } },
        plugins: {
            legend: { position: 'top', align: 'end', labels: { color: c.text, font: { size: f, weight: '600' }, boxWidth: 10, boxHeight: 10, padding: 16, usePointStyle: true, pointStyle: 'circle' } },
            tooltip: { titleFont: { size: f }, bodyFont: { size: f }, padding: 10, callbacks: { label: (x) => ` ${x.dataset.label} : ${x.parsed.y}%` } },
        },
        scales: {
            x: { ticks: { color: c.sub, font: { size: f } }, grid: { color: c.grid } },
            y: { min: 0, max: 100, ticks: { color: c.sub, font: { size: f }, stepSize: 20, callback: (v) => `${v}%` }, grid: { color: c.grid } },
        },
    };
});

// 히트맵 판 높이 — 보기를 바꾸면 판이 새로 생긴다 → 다시 잰다
let ro = null;
watch(stage, (el, old) => {
    if (old) ro?.unobserve(old);
    if (el) ro?.observe(el);
});

onMounted(() => {
    ro = new ResizeObserver(([e]) => { boxH.value = e.contentRect.height; });
    if (stage.value) ro.observe(stage.value);
    window.addEventListener('resize', onResize);
});
onBeforeUnmount(() => {
    ro?.disconnect();
    window.removeEventListener('resize', onResize);
});
</script>

<style scoped>
.er { position: absolute; inset: 0; display: grid; grid-template-columns: 2fr 1fr; gap: 1.3vh; padding: 1.3vh; }

/* 범례 · 쪽 · 보기 바꾸기 */
.er-legend { display: flex; align-items: center; gap: 0.6vh; font-size: 1.35vh; }
.er-legend i { width: 1.4vh; height: 1.4vh; border-radius: 0.3vh; border: 1px solid var(--m-border); }
.er-legend i.missing { display: grid; place-content: center; font-style: normal; }
.er-legend i.future { margin-left: 0.8vh; border-style: dashed; }
.er-legend b { font-size: 1.25vh; font-weight: 600; color: var(--m-mute); }
.er-legend b.lo { margin-left: 1.4vh; }
.er-legend .bar { width: 12vh; height: 1.1vh; border-radius: 0.6vh; background: linear-gradient(90deg, color-mix(in srgb, var(--m-heat) 12%, var(--m-heat-0)), var(--m-heat)); }
.er-pager { display: flex; align-items: center; gap: 0.5vh; margin-left: 1.4vh; }
.er-pager i { width: 0.9vh; height: 0.9vh; border-radius: 50%; background: var(--m-border); transition: background 0.3s, width 0.3s; }
.er-pager i.on { width: 2.2vh; border-radius: 0.5vh; background: var(--m-bar); }
.er-pager b { margin-left: 0.6vh; font-size: 1.4vh; font-weight: 600; color: var(--m-mute); font-variant-numeric: tabular-nums; }
.er-toggle { display: inline-flex; margin-left: 1.6vh; padding: 0.3vh; border-radius: 0.9vh; background: var(--m-surface-2); border: 1px solid var(--m-border); }
.er-toggle button { padding: 0.45vh 1.3vh; border-radius: 0.65vh; font-size: 1.35vh; font-weight: 700; color: var(--m-sub); background: transparent; border: 0; cursor: pointer; transition: color 0.2s, background 0.2s; }
.er-toggle button:hover { color: var(--m-accent); }
.er-toggle button.on { color: var(--m-surface); background: var(--m-accent); }   /* 글자 = 판 색 ( 밝게 흰 · 어둡게 남색 ) */

/* 히트맵 */
.er-map { position: absolute; inset: 0; display: flex; flex-direction: column; gap: 0.2vh; }
.er-row { display: grid; grid-template-columns: var(--er-cols); gap: 0.3vh; min-height: 0; }
.er-head { flex: none; height: 3vh; align-items: center; padding: 0 3px; font-size: 1.3vh; font-weight: 700; color: var(--m-sub); }
.er-head .er-name, .er-head .er-avg { font-size: 1.3vh; color: var(--m-sub); }
.er-h { text-align: center; font-variant-numeric: tabular-nums; border-radius: 0.5vh; }
.er-h.now { color: var(--m-now-text); background: var(--m-now); }   /* 지금 시각 = 주황 ( 칸의 파랑과 구분 ) */
.er-stage { flex: 1; min-height: 0; position: relative; overflow: hidden; }
.er-rows { position: absolute; inset: 0; box-sizing: border-box; display: grid; row-gap: 0.4vh; align-content: start; }
.er-slide-enter-active, .er-slide-leave-active { transition: transform 0.7s cubic-bezier(0.22, 0.61, 0.36, 1), opacity 0.7s; }
.er-slide-enter-from { transform: translateY(100%); opacity: 0.3; }
.er-slide-leave-to { transform: translateY(-100%); opacity: 0.3; }
.back .er-slide-enter-from { transform: translateY(-100%); }   /* 앞 장으로 넘기면 반대로 ( 12-22 ) */
.back .er-slide-leave-to { transform: translateY(100%); }

.er-name { display: flex; align-items: center; padding-left: 0.4vh; font-size: 1.55vh; font-weight: 700; color: var(--m-text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.er-cell { display: flex; align-items: center; justify-content: center; min-width: 0; border-radius: 0.5vh; font-size: 1.25vh; font-weight: 700; color: var(--m-text-2); font-variant-numeric: tabular-nums; background: var(--m-heat-0); transition: background 0.3s; }
.er-cell.strong { color: var(--m-heat-text); }
.er-cell.missing, .er-legend i.missing { background: var(--m-heat-idle); color: var(--m-sub); }
.er-cell.future { background: transparent; border: 1px dashed var(--m-border); }
.er-cell.now { box-shadow: 0 0 0 2px var(--m-now); }
.er-avg { display: flex; align-items: center; justify-content: flex-end; gap: 0.2vh; padding-right: 0.4vh; font-size: 1.3vh; color: var(--m-sub); }
.er-avg b { font-size: 1.75vh; font-weight: 800; color: var(--m-text); font-variant-numeric: tabular-nums; }
.er-avg small { font-size: 1.1vh; color: var(--m-mute); }

/* 차트 — 장 넘김은 옆으로 밀기 */
.er-chart-stage { position: absolute; inset: 0; overflow: hidden; }
.er-chart { position: absolute; inset: 0; }
.er-empty { position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%); padding: 1vh 2vh; border-radius: 0.8vh; font-size: 1.6vh; color: var(--m-sub); background: var(--m-surface); }
.er-side-enter-active, .er-side-leave-active { transition: transform 0.7s cubic-bezier(0.22, 0.61, 0.36, 1), opacity 0.7s; }
.er-side-enter-from { transform: translateX(100%); opacity: 0.3; }
.er-side-leave-to { transform: translateX(-100%); opacity: 0.3; }
.back .er-side-enter-from { transform: translateX(-100%); }
.back .er-side-leave-to { transform: translateX(100%); }
</style>
