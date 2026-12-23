<!-- 설비별 생산실적 ( 모니터링 12003 · 11-26 ) — 「얼마나 만들었나」 ( 결과 · 숫자 ) · 가운데만 ( 머리 · 아래 · 메뉴 · 밝게 / 어둡게는 MonitorLayout 공통 )
     - 목표는 쓰지 않는다 ( 11-26 — 현장 목표치는 믿기 어렵다 · 만든 양 · 양품 · 불량만 )
     - 위 : 큰 숫자 4칸 — 오늘 생산량 · 양품( 양품률 ) · 불량( 불량률 ) · 불량 가장 많은 설비
     - 왼쪽 : SKFI 설비별 생산량 막대 ( 양품 + 불량 + 판정 미확인 수량 )
     - 오른쪽 : 사이클 원장 기준 시간대별 누적 생산량과 최근 생산 사이클 -->
<template>
    <div class="pr">
        <!-- 큰 숫자 -->
        <div class="pr-stats">
            <MonitorStat label="오늘 생산량" :value="num(sum.made)" :unit="sum.made == null ? '' : 'EA'" :sub="sum.productionLabel" tone="accent" />
            <MonitorStat label="양품" :value="num(sum.good)" :unit="sum.good == null ? '' : 'EA'" :sub="qualityLabel(sum.good)" tone="on" />
            <MonitorStat label="불량" :value="num(sum.bad)" :unit="sum.bad == null ? '' : 'EA'" :sub="qualityLabel(sum.bad)" tone="off" />
            <MonitorStat label="불량 최다 설비" :value="worst.name" :sub="worst.label" tone="now" />
        </div>

        <div class="pr-main">
            <!-- 설비별 생산량 -->
            <MonitorPanel title="설비별 생산량" :slide-on="pages > 1" :slide-cycle="cycle">
                <template #sub>{{ data.equipments.length }}대</template>
                <template #right>
                    <span class="pr-key"><i class="g"></i>양품<i class="b"></i>불량<i class="p"></i>판정 미확인</span>
                    <span v-if="pages > 1" class="pr-pager">
                        <i v-for="p in pages" :key="p" :class="{ on: p - 1 === pageNo }"></i>
                        <b>{{ pageNo + 1 }} / {{ pages }}</b>
                        <MonitorPageArrows @step="step" />
                    </span>
                </template>
                <div class="pr-stage" :class="{ back }">
                    <Transition name="pr-side">
                        <div :key="`${pageNo}-${chartKey}`" class="pr-chart">
                            <Bar v-if="sum.made != null" :data="barData" :options="barOptions" />
                            <div v-else class="pr-empty">조회된 생산량이 없습니다.</div>
                        </div>
                    </Transition>
                </div>
            </MonitorPanel>

            <div class="pr-right">
                <!-- 시간대별 누적 -->
                <MonitorPanel title="시간대별 누적 생산량">
                    <template #sub>사이클 원장 · 직전 분까지</template>
                    <div v-if="data.hourly.some(x => x.actual != null)" class="pr-chart">
                        <Line :key="chartKey" :data="cumData" :options="cumOptions" />
                    </div>
                    <div v-else class="pr-empty">조회된 시간별 실적이 없습니다.</div>
                </MonitorPanel>

                <!-- 최근 실적 -->
                <MonitorPanel title="최근 생산 사이클">
                    <div v-if="data.feed.length" class="pr-feed">
                        <TransitionGroup name="pr-feed" tag="ul">
                            <li v-for="f in data.feed" :key="f.id">
                                <span class="at">{{ f.at }}</span>
                                <span class="eq" :title="f.equip">{{ f.equip }}</span>
                                <span class="it" :title="f.item">{{ f.item || '—' }}</span>
                                <span class="duration">{{ num(f.seconds) }}<small v-if="f.seconds != null">초</small></span>
                                <span class="quality" :class="f.quality">{{ qualityText[f.quality] || '미확인' }}</span>
                            </li>
                        </TransitionGroup>
                    </div>
                    <div v-else class="pr-empty">조회된 생산 사이클이 없습니다.</div>
                </MonitorPanel>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, computed, onMounted, onBeforeUnmount } from 'vue';
import { Bar, Line } from 'vue-chartjs';
import { Chart as ChartJS, BarElement, LineElement, PointElement, CategoryScale, LinearScale, Tooltip, Legend, Filler } from 'chart.js';
import MonitorPanel from '@core/Components/Monitor/MonitorPanel.vue';
import MonitorPageArrows from '@core/Components/Monitor/MonitorPageArrows.vue';
import MonitorStat from '@core/Components/Monitor/MonitorStat.vue';
import { useMonitorData } from '@core/Components/Monitor/useMonitorData';
import { chartColors, monitorDark } from '@core/Components/Monitor/monitorTheme';
import { useSlideTimer } from '@core/Components/Monitor/monitorSettings';

ChartJS.register(BarElement, LineElement, PointElement, CategoryScale, LinearScale, Tooltip, Legend, Filler);

const BAR_PER = 10;   // 막대 한 장에 설비 수
const data = useMonitorData('result');
const qualityText = { Good: '양품', Bad: '불량', Unknown: '미확인' };
const num = (v) => v == null ? '—' : Number(v).toLocaleString();

// 품질 데이터가 없는 설비도 생산량에는 포함한다. 미판정 수량은 양품률과 불량률에서 제외한다.
const hasQuality = (e) => e.good != null && e.bad != null;
const unclassified = (e) => e.production == null ? null : Math.max(0, e.production - (e.good ?? 0) - (e.bad ?? 0));
const sum = computed(() => {
    const rows = data.equipments;
    const reported = rows.filter(e => e.production != null);
    const quality = rows.filter(hasQuality);
    const total = (items, key) => items.length ? items.reduce((s, e) => s + e[key], 0) : null;
    const good = total(quality, 'good');
    const bad = total(quality, 'bad');
    return {
        made: total(reported, 'production'), good, bad,
        judged: quality.length ? good + bad : null,
        qualityCount: quality.length,
        productionLabel: reported.length
            ? `집계 ${reported.length}/${rows.length}대 · 생산 ${reported.filter(e => e.production > 0).length}대`
            : '생산량 미수집',
    };
});
const qualityLabel = (value) => {
    if (value == null) return '품질 데이터 미수집';
    if (!sum.value.judged) return '판정 내역 없음';
    return `판정 기준 ${(value / sum.value.judged * 100).toFixed(1)}% · 집계 ${sum.value.qualityCount}/${data.equipments.length}대`;
};

const worst = computed(() => {
    if (sum.value.judged == null) return { name: '—', label: '품질 데이터 미수집' };
    if (!sum.value.judged) return { name: '—', label: '판정 내역 없음' };
    if (!sum.value.bad) return { name: '없음', label: '판정 수량 중 불량 없음' };
    const w = data.equipments.filter(hasQuality).sort((a, b) => b.bad - a.bad)[0];
    const rate = (w.bad / (w.good + w.bad) * 100).toFixed(1);
    return { name: w.name, label: `불량 ${num(w.bad)} EA · 판정 기준 ${rate}%` };
});

const ranked = computed(() => [...data.equipments].sort((a, b) => (b.production ?? -1) - (a.production ?? -1)));
const pages = computed(() => Math.max(1, Math.ceil(ranked.value.length / BAR_PER)));
const per = computed(() => Math.ceil(ranked.value.length / pages.value));
const { pageNo, cycle, step, back } = useSlideTimer(pages);   // 시스템 설정 초마다 ( 진행 막대 cycle )
const pageEquip = computed(() => ranked.value.slice(pageNo.value * per.value, (pageNo.value + 1) * per.value));

// ---- 차트 공통 ( 글자 크기 · 색 ) ----
const winH = ref(window.innerHeight);
const onResize = () => { winH.value = window.innerHeight; };
const fontPx = computed(() => Math.max(12, Math.round(winH.value * 0.013)));
const chartKey = computed(() => `${monitorDark.value ? 'd' : 'l'}${fontPx.value}`);
const axes = (c, f, yFmt = (v) => v.toLocaleString()) => ({
    x: { ticks: { color: c.sub, font: { size: f, weight: '600' } }, grid: { display: false } },
    y: { beginAtZero: true, ticks: { precision: 0, color: c.sub, font: { size: f }, callback: yFmt }, grid: { color: c.grid } },
});

const barData = computed(() => {
    const c = chartColors.value;
    const eq = pageEquip.value;
    return {
        labels: eq.map(e => e.production == null ? `${e.name} (미수집)` : e.name),
        datasets: [
            { label: '양품', data: eq.map(e => e.good), backgroundColor: c.on, borderRadius: 6, stack: 'made', barPercentage: 0.75, categoryPercentage: 0.75 },
            { label: '불량', data: eq.map(e => e.bad), backgroundColor: c.off, borderRadius: 6, stack: 'made', barPercentage: 0.75, categoryPercentage: 0.75 },
            { label: '판정 미확인', data: eq.map(unclassified), backgroundColor: c.sub, borderRadius: 6, stack: 'made', barPercentage: 0.75, categoryPercentage: 0.75 },
        ],
    };
});
const barOptions = computed(() => {
    const c = chartColors.value, f = fontPx.value;
    return {
        responsive: true, maintainAspectRatio: false, animation: { duration: 600 },
        plugins: { legend: { display: false }, tooltip: { titleFont: { size: f }, bodyFont: { size: f }, padding: 10, callbacks: { label: (x) => ` ${x.dataset.label} : ${x.parsed.y.toLocaleString()} EA` } } },
        scales: { ...axes(c, f), x: { ...axes(c, f).x, stacked: true }, y: { ...axes(c, f).y, stacked: true } },
    };
});

const cumData = computed(() => {
    const c = chartColors.value;
    return {
        labels: data.hourly.map(x => `${String(x.h).padStart(2, '0')}시`),
        datasets: [
            { label: '실적 누적', data: data.hourly.map(x => x.actual), borderColor: c.series[0], backgroundColor: `${c.series[0]}33`, borderWidth: 3, pointRadius: 2, fill: true, cubicInterpolationMode: 'monotone' },
        ],
    };
});
const cumOptions = computed(() => {
    const c = chartColors.value, f = fontPx.value;
    return {
        responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
        plugins: {
            legend: { display: false },
            tooltip: { titleFont: { size: f }, bodyFont: { size: f }, callbacks: { label: (x) => ` ${x.dataset.label} : ${(x.parsed.y ?? 0).toLocaleString()} EA` } },
        },
        scales: axes(c, f, (v) => v >= 1000 ? `${Math.round(v / 1000)}k` : v),
    };
});

onMounted(() => window.addEventListener('resize', onResize));
onBeforeUnmount(() => window.removeEventListener('resize', onResize));
</script>

<style scoped>
.pr { position: absolute; inset: 0; display: flex; flex-direction: column; gap: 1.3vh; padding: 1.3vh; }
.pr-stats { flex: 0 0 13vh; display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 1.3vh; }
.pr-main { flex: 1; min-height: 0; display: grid; grid-template-columns: 1.7fr 1fr; gap: 1.3vh; }
.pr-right { min-height: 0; display: grid; grid-template-rows: 1fr 1.15fr; gap: 1.3vh; }

.pr-key { display: flex; align-items: center; gap: 0.5vh; }
.pr-key i { width: 1.3vh; height: 1.3vh; border-radius: 0.3vh; margin-left: 0.9vh; }
.pr-key i.g { background: var(--m-on); }
.pr-key i.b { background: var(--m-off); }
.pr-key i.p { background: var(--m-sub); }
.pr-pager { display: flex; align-items: center; gap: 0.5vh; margin-left: 1.4vh; }
.pr-pager i { width: 0.9vh; height: 0.9vh; border-radius: 50%; background: var(--m-border); transition: width 0.3s, background 0.3s; }
.pr-pager i.on { width: 2.2vh; border-radius: 0.5vh; background: var(--m-bar); }
.pr-pager b { margin-left: 0.6vh; font-size: 1.4vh; font-weight: 600; color: var(--m-mute); }

.pr-stage { position: absolute; inset: 0; overflow: hidden; }
.pr-chart { position: absolute; inset: 0; }
.pr-side-enter-active, .pr-side-leave-active { transition: transform 0.7s cubic-bezier(0.22, 0.61, 0.36, 1), opacity 0.7s; }
.pr-side-enter-from { transform: translateX(100%); opacity: 0.3; }
.pr-side-leave-to { transform: translateX(-100%); opacity: 0.3; }
.back .pr-side-enter-from { transform: translateX(-100%); }   /* 앞 장으로 넘기면 반대로 ( 12-22 ) */
.back .pr-side-leave-to { transform: translateX(100%); }

/* 최근 실적 */
.pr-empty { height: 100%; display: grid; place-items: center; font-size: 1.6vh; color: var(--m-sub); }
.pr-feed { position: absolute; inset: 0; overflow: hidden; -webkit-mask-image: linear-gradient(#000 82%, transparent); mask-image: linear-gradient(#000 82%, transparent); }   /* 아래 줄은 흐리게 사라짐 */
.pr-feed ul { display: flex; flex-direction: column; gap: 0.6vh; }
.pr-feed li { display: grid; grid-template-columns: auto minmax(0, 0.75fr) minmax(0, 1fr) auto 6vh; align-items: center; gap: 1vh; padding: 0.9vh 1.2vh; border-radius: 0.8vh; background: var(--m-surface-2); border: 1px solid var(--m-border-soft); font-size: 1.5vh; }
.pr-feed .at { color: var(--m-mute); font-weight: 600; font-variant-numeric: tabular-nums; }
.pr-feed .eq, .pr-feed .it { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.pr-feed .eq { color: var(--m-accent); font-weight: 800; }
.pr-feed .it { color: var(--m-text); font-weight: 600; }
.pr-feed .duration { font-weight: 800; color: var(--m-text); font-variant-numeric: tabular-nums; }
.pr-feed .duration small { font-size: 1.1vh; font-weight: 500; color: var(--m-mute); margin-left: 0.3vh; }
.pr-feed .quality { font-size: 1.25vh; font-weight: 700; color: var(--m-sub); background: var(--m-idle-soft); padding: 0.2vh 0.8vh; border-radius: 99px; text-align: center; }
.pr-feed .quality.Bad { color: var(--m-off-text); background: var(--m-off-soft); }
.pr-feed .quality.Good { color: var(--m-on-text); background: var(--m-on-soft); }
.pr-feed-enter-active { transition: transform 0.5s ease, opacity 0.5s ease, background 1.5s; }
.pr-feed-enter-from { transform: translateY(-100%); opacity: 0; background: var(--m-accent-soft); }
.pr-feed-move { transition: transform 0.5s ease; }
.pr-feed-leave-active { display: none; }
</style>
