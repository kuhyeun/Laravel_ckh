<!-- 생산종합현황 ( 모니터링 12001 · 11-26 ) — 가운데만 ( 머리 · 아래 · 메뉴 이동 · 밝게 / 어둡게는 MonitorLayout 공통 )
     - 왼쪽 : 설비별 실시간 현황 — 세로 끝까지 · 칸 수는 판 크기로 계산( 카드 최소 크기 기준 )
         다 들어가면 그 수에 맞춰 칸을 늘려 채운다 / 안 들어가면 장 수만큼 고르게 나눠( 마지막 장도 꽉 차게 ) · 10초마다 옆으로 밀며 다음 장
     - 오른쪽 : 오늘 생산 계획 ( MonitorPlanPanel — 설비별 가동률과 같은 판 )
     - 생산 수량은 SKFI 집계, 양품률은 판정이 끝난 수량 기준. 품목과 생산 계획은 MES에서 가져온다. -->
<template>
    <div class="pm">
        <!-- 설비별 실시간 현황 -->
        <MonitorPanel title="설비별 실시간 현황" :slide-on="pages > 1" :slide-cycle="cycle">
            <template #right>
                <span class="pm-legend">
                    <i class="dot on"></i>가동 {{ count.RUN }}
                    <i class="dot idle"></i>대기 {{ count.IDLE }}
                    <i class="dot off"></i>정지 {{ count.STOP }}
                    <template v-if="count.UNKNOWN"><i class="dot unknown"></i>{{ STATUS_LABEL.UNKNOWN }} {{ count.UNKNOWN }}</template>
                </span>
                <span v-if="pages > 1" class="pm-pager">
                    <i v-for="p in pages" :key="p" :class="{ on: p - 1 === pageNo }"></i>
                    <b>{{ pageNo + 1 }} / {{ pages }}</b>
                    <MonitorPageArrows @step="step" />
                </span>
            </template>
            <div ref="stage" class="pm-stage" :class="{ back }">
                <Transition name="pm-slide">
                    <div :key="pageNo" class="pm-equip-grid" :style="gridStyle">
                        <div v-for="eq in pageItems" :key="eq.id" class="pm-card m-card" :class="eq.state.toLowerCase()">
                            <div class="pm-card-head">
                                <span class="pm-card-name" :title="eq.name">{{ eq.name }}</span>
                                <span class="pm-state m-card-st" :title="eq.reason">{{ eq.state === 'UNKNOWN' && eq.reason ? eq.reason : STATUS_LABEL[eq.state] }}</span>
                            </div>
                            <div class="pm-card-body">
                                <div class="pm-donut">
                                    <Doughnut :data="donutData(eq)" :options="donutOptions" />
                                    <div class="pm-donut-center">
                                        <div class="pct">{{ goodRate(eq) }}<small v-if="judged(eq)">%</small></div>
                                        <div class="lbl">판정 양품률</div>
                                    </div>
                                </div>
                                <!-- 생산 · 양품 · 불량 ( 오늘 실적 합 · 목표는 쓰지 않는다 — 11-26 ) : 이름 위 · 숫자 아래 -->
                                <div class="pm-info">
                                    <div><span class="k">생산<template v-if="eq.pending"> · 미판정 {{ num(eq.pending) }}</template></span><span class="v">{{ num(eq.production) }}<small v-if="eq.production != null">EA</small></span></div>
                                    <div class="row2">
                                        <div><span class="k">양품</span><span class="v good">{{ num(eq.good) }}</span></div>
                                        <div><span class="k">불량</span><span class="v bad" :class="{ zero: !eq.bad }">{{ num(eq.bad) }}</span></div>
                                    </div>
                                </div>
                            </div>
                            <div class="pm-card-item" :class="{ idle: !eq.job?.item && !eq.program }">
                                <div v-if="eq.job?.item || !eq.program" :title="eq.job?.item"><span>{{ eq.source === 'RECENT' ? '최근 품목' : '품목' }}</span>{{ eq.job?.item || '—' }}</div>
                                <div v-if="eq.program" :title="eq.program"><span>NC</span>{{ eq.program }}</div>
                            </div>
                        </div>
                    </div>
                </Transition>
            </div>
        </MonitorPanel>

        <!-- 오늘 생산 계획 -->
        <MonitorPlanPanel :plans="data.plans" />
    </div>
</template>

<script setup>
import { computed } from 'vue';
import { Doughnut } from 'vue-chartjs';
import { Chart as ChartJS, ArcElement, Tooltip } from 'chart.js';
import MonitorPanel from '@core/Components/Monitor/MonitorPanel.vue';
import MonitorPageArrows from '@core/Components/Monitor/MonitorPageArrows.vue';
import MonitorPlanPanel from '@core/Components/Monitor/MonitorPlanPanel.vue';
import { useMonitorData, stateCounts, STATUS_LABEL } from '@core/Components/Monitor/useMonitorData';
import { chartColors } from '@core/Components/Monitor/monitorTheme';
import { useCardPager } from '@core/Components/Monitor/useMonitorPager';

ChartJS.register(ArcElement, Tooltip);

const data = useMonitorData('overview');
const equipments = computed(() => data.equipments);
const count = computed(() => stateCounts(equipments.value));

const { stage, gridStyle, pageNo, pages, pageItems, cycle, step, back } = useCardPager(equipments);

const num = (v) => v == null ? '—' : Number(v).toLocaleString();
const judged = (eq) => eq.good != null && eq.bad != null ? eq.good + eq.bad : null;
const goodRate = (eq) => judged(eq) ? Math.round(eq.good / judged(eq) * 1000) / 10 : '—';
const donutData = (eq) => {
    const c = chartColors.value;
    return {
        labels: ['양품', '불량'],
        datasets: [{ data: judged(eq) ? [eq.good, eq.bad] : [0, 1], backgroundColor: judged(eq) ? [c.on, c.off] : [c.track, c.track], borderWidth: 0, borderRadius: 4 }],
    };
};
const donutOptions = {
    responsive: true, maintainAspectRatio: false, cutout: '74%',
    plugins: { legend: { display: false }, tooltip: { enabled: false } },
    animation: { duration: 700 },
};
</script>

<style scoped>
.pm { position: absolute; inset: 0; display: grid; grid-template-columns: 2fr 1fr; gap: 1.3vh; padding: 1.3vh; }

.pm-legend { display: flex; align-items: center; gap: 0.6vh; }
.pm-legend .dot { width: 1vh; height: 1vh; border-radius: 50%; margin-left: 0.8vh; }
.pm-legend .dot.on { background: var(--m-on); }
.pm-legend .dot.idle { background: var(--m-idle); }
.pm-legend .dot.unknown { background: var(--m-maint); }
.pm-legend .dot.off { background: var(--m-off); }
.pm-pager { display: flex; align-items: center; gap: 0.5vh; margin-left: 1.4vh; }
.pm-pager i { width: 0.9vh; height: 0.9vh; border-radius: 50%; background: var(--m-border); transition: background 0.3s, width 0.3s; }
.pm-pager i.on { width: 2.2vh; border-radius: 0.5vh; background: var(--m-bar); }
.pm-pager b { margin-left: 0.6vh; font-size: 1.4vh; font-weight: 600; color: var(--m-mute); font-variant-numeric: tabular-nums; }

/* 설비 판 — 장 넘김은 옆으로 밀기 */
.pm-stage { position: absolute; inset: 0; overflow: hidden; }
.pm-equip-grid { position: absolute; inset: 0; display: grid; gap: 1.2vh; }
.pm-slide-enter-active, .pm-slide-leave-active { transition: transform 0.7s cubic-bezier(0.22, 0.61, 0.36, 1), opacity 0.7s; }
.pm-slide-enter-from { transform: translateX(100%); opacity: 0.4; }
.pm-slide-leave-to { transform: translateX(-100%); opacity: 0.4; }
.back .pm-slide-enter-from { transform: translateX(-100%); }   /* 앞 장으로 넘기면 반대로 ( 12-22 ) */
.back .pm-slide-leave-to { transform: translateX(100%); }

/* 설비 카드 */
/*   색 · 점 · 깜빡임은 공통 카드( MonitorLayout .m-card — 정상은 차분 · 정지만 빨강으로 꽉 채움 · 12-15 ) · 정지면 도넛 뒤에 흰 원판( 빨강 위에서 도넛 색이 묻히지 않게 ) */
.pm-card { --card-dot: 1vh; container-type: size; position: relative; min-width: 0; min-height: 0; display: flex; flex-direction: column; gap: 0.8vh; padding: 1.2vh 1.3vh; border-radius: 1.1vh; overflow: hidden; }
.pm-card-head { flex: none; display: flex; align-items: center; justify-content: space-between; gap: 0.6vh; }
.pm-card-name { font-size: 1.95vh; font-weight: 800; color: var(--card-name); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.pm-state { flex: none; font-size: 1.4vh; font-weight: 800; color: var(--card-st); }
.pm-card-body { flex: 1; min-height: 0; display: flex; align-items: center; justify-content: space-around; gap: 1.2vh; }
.pm-donut { position: relative; flex: none; width: calc(10.5vh - 4px); height: calc(10.5vh - 4px); }   /* 4px 줄임 ( 11-26 · 칸 밖으로 삐져나오던 것 ) */
.pm-card.stop .pm-donut { border-radius: 50%; background: var(--m-surface); box-shadow: 0 0 0 0.4vh var(--m-surface); }
.pm-donut-center { position: absolute; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; pointer-events: none; }
.pm-donut-center .pct { font-size: 2.05vh;   /* 98.9% 처럼 소수점이 붙어도 고리 안에 */ font-weight: 800; color: var(--m-text); line-height: 1; font-variant-numeric: tabular-nums; }
.pm-donut-center .pct small { font-size: 1.2vh; font-weight: 700; color: var(--m-sub); margin-left: 0.1vh; }
.pm-donut-center .lbl { font-size: 1.1vh; color: var(--m-mute); margin-top: 0.4vh; }
.pm-info { flex: 0 1 auto; min-width: 0; display: flex; flex-direction: column; gap: 1vh; }
.pm-info > div { display: flex; flex-direction: column; align-items: flex-end; line-height: 1.15; }
.pm-info .k { font-size: 1.25vh; color: var(--card-mute); }
.pm-info .v { font-size: 2.1vh; font-weight: 800; color: var(--card-name); font-variant-numeric: tabular-nums; white-space: nowrap; }
.pm-info .v small { font-size: 1.15vh; font-weight: 500; color: var(--card-mute); margin-left: 0.3vh; }
.pm-info .row2 { flex-direction: row; gap: 1.4vh; }
.pm-info .row2 > div { display: flex; flex-direction: column; align-items: flex-end; }
.pm-info .v.good { font-size: 1.75vh; color: var(--m-on-text); }
.pm-info .v.bad { font-size: 1.75vh; color: var(--m-off-text); }
.pm-info .v.bad.zero { color: var(--m-mute); }
.pm-card.stop .pm-info .v.good, .pm-card.stop .pm-info .v.bad { color: #ffffff; }
.pm-card.stop .pm-info .v.bad.zero { color: var(--card-mute); }
.pm-card-item { flex: none; display: flex; gap: 1vh; min-height: 1.5em; padding: 0.6vh 1vh; border-radius: 0.7vh; background: var(--m-surface); border: 1px solid var(--m-border-soft); font-size: 1.5vh; font-weight: 700; color: var(--m-accent); }
.pm-card-item div { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.pm-card-item span { font-size: 1.2vh; font-weight: 500; color: var(--m-mute); margin-right: 0.8vh; }
.pm-card-item.idle { color: var(--m-mute); }
/* 설비가 적은 현장의 큰 카드에서는 현황 숫자와 도넛도 함께 키운다. */
@container (min-height: 26vh) and (min-width: 42vh) {
    .pm-card-name { font-size: 2.5vh; }
    .pm-state { font-size: 1.85vh; }
    .pm-donut { width: 16vh; height: 16vh; }
    .pm-donut-center .pct { font-size: 3vh; }
    .pm-donut-center .lbl { font-size: 1.5vh; }
    .pm-info .k { font-size: 1.8vh; }
    .pm-info .v { font-size: 3.6vh; }
    .pm-info .v small { font-size: 1.5vh; }
    .pm-info .row2 { gap: 3vh; }
    .pm-info .v.good, .pm-info .v.bad { font-size: 2.6vh; }
    .pm-card-item { font-size: 1.8vh; }
}
</style>
