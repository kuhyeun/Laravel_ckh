<!-- 위치 화면의 도면과 설비 상태는 SKFI 공장 배치도, 작업지시와 별도 실적은 MES 기준이다. -->
<template>
    <div class="ls">
        <!-- 위 : 가동 정보 -->
        <div class="ls-stats">
            <MonitorStat v-for="(tone, state) in statusTones" :key="state" toggle class="ls-filter"
                :label="STATUS_LABEL[state]" :value="count[state]" unit="대" :tone="tone"
                :sub="state === 'STOP' ? longestStop : `전체의 ${share(count[state])}%`"
                :aria-label="`${STATUS_LABEL[state]} ${count[state]}대`" :aria-pressed="selected === state"
                :title="selected === state ? '전체 설비 보기' : `${STATUS_LABEL[state]} 설비 강조`"
                @click="selected = selected === state ? '' : state" />
            <MonitorStat label="평균 가동률" :value="avgRate ?? '—'" :unit="avgRate == null ? '' : '%'" :sub="`이력 수집 ${measured.length}/${rows.length}대`" tone="accent" />
            <MonitorStat label="오늘 생산" :value="todayQty == null ? '—' : fmtNum(todayQty)" :unit="todayQty == null ? '' : 'EA'" :sub="`SKFI 집계 ${reported.length}/${rows.length}대`" tone="now" />
        </div>

        <div class="ls-main">
            <SkfiFloor :status="selected" @machines="machines = $event" />

            <div class="ls-side">
                <MonitorPanel title="정지 · 대기 · 미확인" :slide-on="alertPages > 1" :slide-cycle="alertCycle">
                    <template #sub>{{ alerts.length }}대</template>
                    <template v-if="alertPages > 1" #right>{{ alertPage + 1 }} / {{ alertPages }} <MonitorPageArrows @step="alertStep" /></template>
                    <div ref="alertStage" class="ls-list" :style="alertListStyle">
                        <div v-for="r in alertItems" :key="r.id" class="al" :class="r.state.toLowerCase()" :style="alertStyle(r)">
                            <span class="dot"></span>
                            <span class="nm" :title="r.name">{{ r.name }}</span>
                            <span class="why" :title="r.reason">{{ r.reason || STATUS_LABEL[r.state] }}</span>
                            <b v-if="r.minutes != null" class="dur">{{ dur(r.minutes) }}</b>
                        </div>
                        <p v-if="!alerts.length" class="ls-none">{{ rows.length ? '모든 설비가 가동 중입니다.' : '연결된 설비가 없습니다.' }}</p>
                    </div>
                </MonitorPanel>
                <MonitorPanel title="오늘 설비별 생산" :slide-on="productionPages > 1" :slide-cycle="productionCycle">
                    <template #sub>많은 순</template>
                    <template v-if="productionPages > 1" #right>{{ productionPage + 1 }} / {{ productionPages }} <MonitorPageArrows @step="productionStep" /></template>
                    <div ref="productionStage" class="ls-list" :style="productionListStyle">
                        <div v-for="r in productionItems" :key="r.id" class="pr" :style="productionStyle(r)">
                            <div class="pr-top">
                                <span class="nm">{{ r.name }}</span>
                                <b class="qty">{{ r.production == null ? '—' : fmtNum(r.production) }}<small v-if="r.production != null"> EA</small></b>
                            </div>
                            <div v-if="r.current || r.program" class="pr-bot">
                                <template v-if="r.current">
                                    <span class="wo">{{ r.current.item || r.current.wo_no }}</span>
                                    <span v-if="r.current.op" class="op" :title="r.current.op">{{ r.current.op }}</span>
                                    <span v-if="r.current.target" class="pct">{{ pct(r.current.qty, r.current.target) }}%</span>
                                </template>
                                <span v-else class="wo mute">{{ r.program }}</span>
                            </div>
                            <div v-if="r.today_runs" class="pr-bot">
                                <span>MES 실적 {{ fmtNum(r.today_qty) }} · {{ r.today_runs }}건</span>
                                <span class="at" :title="[r.last_at, r.operator].filter(Boolean).join(' · ')">{{ r.last_at }}<template v-if="r.operator"> · {{ r.operator }}</template></span>
                            </div>
                        </div>
                        <p v-if="!producing.length" class="ls-none">오늘 설비 실적이 없습니다.</p>
                    </div>
                </MonitorPanel>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, computed, shallowRef } from 'vue';
import SkfiFloor from '@core/Components/Skfi/SkfiFloor.vue';
import { locationRow } from '@core/Components/Skfi/floorStream';
import MonitorPanel from '@core/Components/Monitor/MonitorPanel.vue';
import MonitorPageArrows from '@core/Components/Monitor/MonitorPageArrows.vue';
import MonitorStat from '@core/Components/Monitor/MonitorStat.vue';
import { useMonitorData, STATUS_LABEL, stateCounts } from '@core/Components/Monitor/useMonitorData';
import { useStackPager } from '@core/Components/Monitor/useMonitorPager';
import { fmtNum } from '@core/Utils/format';

const data = useMonitorData('location');
const statusTones = { RUN: 'on', IDLE: 'idle', STOP: 'off', UNKNOWN: 'text' };
const selected = ref('');
const machines = shallowRef(null);
// 도면, 상단 상태별 대수, 우측 목록은 같은 시점의 PLC 상태를 사용한다.
const rows = computed(() => {
    if (!machines.value) return data.equipments;
    return data.equipments.filter(row => machines.value.has(row.id))
        .map(row => locationRow(row, machines.value.get(row.id)));
});
const count = computed(() => stateCounts(rows.value));
const share = (n) => rows.value.length ? Math.round(n / rows.value.length * 100) : 0;
const measured = computed(() => rows.value.filter(r => r.rate != null));
const avgRate = computed(() => measured.value.length ? Math.round(measured.value.reduce((s, r) => s + r.rate, 0) / measured.value.length) : null);
const reported = computed(() => rows.value.filter(r => r.production != null));
const todayQty = computed(() => reported.value.length ? reported.value.reduce((s, r) => s + r.production, 0) : null);
const dur = (m) => m >= 60 ? `${Math.floor(m / 60)}시간 ${m % 60}분` : `${m}분`;
const pct = (a, b) => b > 0 ? Math.min(100, Math.round(a / b * 100)) : 0;
const longestStop = computed(() => {
    const s = rows.value.filter(r => r.state === 'STOP' && r.minutes != null).sort((a, b) => b.minutes - a.minutes)[0];
    return s ? `최장 정지 · ${s.name} ${dur(s.minutes)}` : `전체의 ${share(count.value.STOP)}%`;
});
const alerts    = computed(() => rows.value.filter(r => r.state !== 'RUN').sort((a, b) => (a.state === 'STOP' ? 0 : 1) - (b.state === 'STOP' ? 0 : 1) || b.minutes - a.minutes));
const producing = computed(() => [...rows.value].sort((a, b) => (b.production ?? -1) - (a.production ?? -1)));
const {
    stage: alertStage, pageItems: alertItems, pages: alertPages, pageNo: alertPage, cycle: alertCycle,
    step: alertStep, listStyle: alertListStyle, rowStyle: alertStyle,
} = useStackPager(alerts, () => 4.4);
const {
    stage: productionStage, pageItems: productionItems, pages: productionPages, pageNo: productionPage, cycle: productionCycle,
    step: productionStep, listStyle: productionListStyle, rowStyle: productionStyle,
} = useStackPager(producing, r => 4.35 + (r.current || r.program ? 2 : 0) + (r.today_runs ? 2 : 0));

</script>

<style scoped>
.ls { position: absolute; inset: 0; display: flex; flex-direction: column; gap: 1.3vh; padding: 1.3vh; }
.ls-stats { flex: 0 0 13vh; display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 1.3vh; }
.ls-filter { text-align: left; font: inherit; cursor: pointer; }
.ls-filter:hover { border-color: var(--tone); }
.ls-filter:focus-visible { outline: 3px solid var(--m-accent); outline-offset: 2px; }
.ls-filter[aria-pressed="true"] {
    border-color: var(--tone); box-shadow: inset 0 0 0 1px var(--tone);
    background: color-mix(in srgb, var(--tone) 9%, var(--m-surface));
}
.ls-filter[aria-pressed="true"]::after {
    content: ''; position: absolute; top: 1.5vh; right: 1.8vh; width: .85vh; height: 1.5vh;
    border: solid var(--tone); border-width: 0 .28vh .28vh 0; transform: rotate(45deg);
}
.ls-main {
    flex: 1; min-height: 0; display: grid; gap: 1.3vh;
    grid-template: minmax(0,1fr) / minmax(0,1fr) clamp(290px,23vw,46vh);
}
.ls-side { min-height: 0; display: grid; grid-template-rows: minmax(0,1fr) minmax(0,1.25fr); gap: 1.3vh; }
@media (max-width: 1000px) {
    .ls-main { grid-template: minmax(0,1fr) 23vh / minmax(0,1fr); }
    .ls-side { grid-template-columns: repeat(2,minmax(0,1fr)); grid-template-rows: minmax(0,1fr); }
    .ls-filter { padding-inline: 1.2vh; }
}

/* 오른쪽 목록 */
.ls-list { position: absolute; inset: 0; overflow: auto; display: flex; flex-direction: column; }
.ls-none { margin: auto; font-size: 1.6vh; color: var(--m-mute); }
.al { --c: var(--m-idle); flex: none; display: grid; grid-template-columns: 1.2vh minmax(0, 1.35fr) minmax(0, 1fr) auto; align-items: center; gap: 1vh; padding: 0.8vh 1.1vh; border-radius: 0.9vh; background: var(--m-surface-2); border: 1px solid var(--m-border-soft); }
.al.stop { --c: var(--m-off); background: var(--m-off-soft); }
.al.unknown { --c: var(--m-sub); }
.al .dot { width: 1.2vh; height: 1.2vh; border-radius: 50%; background: var(--c); }
.al .nm { font-size: 1.7vh; font-weight: 800; color: var(--m-text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.al .why { font-size: 1.4vh; color: var(--m-text-2); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.al .dur { font-size: 1.6vh; font-weight: 800; color: var(--c); font-variant-numeric: tabular-nums; }
.al.stop .dur { color: var(--m-off-text); }
.pr { flex: none; display: flex; flex-direction: column; justify-content: center; line-height: 1.25; padding: 0 1.1vh; border-radius: 0.9vh; background: var(--m-surface-2); border: 1px solid var(--m-border-soft); }
.pr-top { display: flex; align-items: baseline; justify-content: space-between; gap: 1vh; }
.pr-top .nm { font-size: 1.7vh; font-weight: 800; color: var(--m-text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.pr-top .qty { font-size: 2.1vh; font-weight: 800; color: var(--m-on-text); font-variant-numeric: tabular-nums; }
.pr-top .qty small { font-size: 1.2vh; font-weight: 600; color: var(--m-mute); }
.pr-bot { margin-top: 0.3vh; display: flex; align-items: center; gap: 0.8vh; font-size: 1.35vh; color: var(--m-text-2); min-width: 0; }
.pr-bot span { min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.pr-bot .wo.mute { color: var(--m-mute); }
.pr-bot .op { flex: none; max-width: 45%; padding: 0 0.6vh; border-radius: 0.4vh; background: var(--m-surface); color: var(--m-sub); }
.pr-bot .pct { flex: none; font-weight: 800; color: var(--m-accent); }
.pr-bot .at { flex: none; max-width: 50%; margin-left: auto; color: var(--m-mute); font-variant-numeric: tabular-nums; }
</style>
