<!-- 설비별 상태현황 ( 모니터링 12005 ) · SKFI 현재 상태와 오늘 자정부터의 분별 이력 -->
<template>
    <div class="es">
        <!-- 상태별 대수 -->
        <div class="es-stats">
            <MonitorStat label="가동" :value="count.RUN" unit="대" :sub="`전체의 ${share(count.RUN)}%`" tone="on" />
            <MonitorStat label="대기" :value="count.IDLE" unit="대" :sub="`전체의 ${share(count.IDLE)}%`" tone="idle" />
            <MonitorStat label="정지" :value="count.STOP" unit="대" :sub="longestStop" tone="off" />
            <MonitorStat :label="STATUS_LABEL.UNKNOWN" :value="count.UNKNOWN" unit="대" :sub="`전체의 ${share(count.UNKNOWN)}%`" tone="text" />
        </div>

        <div class="es-main">
            <!-- 설비 타일 -->
            <MonitorPanel title="설비 상태" :slide-on="tilePages > 1" :slide-cycle="tileCycle">
                <template #sub>{{ list.length }}대</template>
                <template #right>
                    <span class="es-key"><i class="run"></i>가동<i class="idle"></i>대기<i class="stop"></i>정지<i class="unknown"></i>{{ STATUS_LABEL.UNKNOWN }}</span>
                    <span v-if="tilePages > 1" class="es-pager">
                        <i v-for="p in tilePages" :key="p" :class="{ on: p - 1 === tilePage }"></i>
                        <b>{{ tilePage + 1 }} / {{ tilePages }}</b>
                    </span>
                </template>
                <div ref="tileStage" class="es-stage">
                    <Transition name="es-side">
                        <div :key="tilePage" class="es-tiles" :style="tileGrid">
                            <div v-for="e in tileItems" :key="e.id" class="es-tile m-card" :class="e.state.toLowerCase()">
                                <div class="top">
                                    <span class="name" :title="e.name">{{ e.name }}</span>
                                    <span class="st m-card-st">{{ STATUS_LABEL[e.state] }}</span>
                                </div>
                                <div class="bottom">
                                    <template v-if="e.state === 'RUN'"><span class="k">가동률</span><b>{{ e.rate == null ? '–' : e.rate + '%' }}</b></template>
                                    <span v-else-if="e.state === 'UNKNOWN'" class="why" :title="e.reason">{{ e.reason || '상태 미수집' }}</span>
                                    <template v-else>
                                        <b v-if="e.minutes != null" class="dur">{{ e.minutes ? dur(e.minutes) + '째' : '1분 미만' }}</b>
                                        <span class="why" :title="e.reason">{{ e.reason || (e.since ? `${e.since}부터` : '') }}</span>
                                    </template>
                                </div>
                            </div>
                        </div>
                    </Transition>
                </div>
            </MonitorPanel>

            <!-- 오늘 상태 띠 -->
            <MonitorPanel title="오늘 상태 흐름" :slide-on="rowPages > 1" :slide-cycle="rowCycle">
                <template #sub>00시 ~ 24시 · 빈 구간은 수집 이력 없음</template>
                <template #right>
                    <span v-if="rowPages > 1" class="es-pager">
                        <i v-for="p in rowPages" :key="p" :class="{ on: p - 1 === rowPage }"></i>
                        <b>{{ rowPage + 1 }} / {{ rowPages }}</b>
                    </span>
                </template>
                <div class="es-tl">
                    <div class="es-tl-row es-tl-head">
                        <div></div>
                        <div class="axis">
                            <span v-for="h in AXIS" :key="h" :style="{ left: `${pos(h * 60)}%` }">{{ pad(h) }}</span>
                        </div>
                        <div class="rate">가동률</div>
                    </div>
                    <div ref="rowStage" class="es-tl-stage">
                        <Transition name="es-up">
                            <div :key="rowPage" class="es-tl-rows" :style="rowStyle">
                                <div v-for="e in rowItems" :key="e.id" class="es-tl-row">
                                    <div class="name" :title="e.name">{{ e.name }}</div>
                                    <div class="track">
                                        <span v-if="!e.segs.length" class="no-data">수집 이력 없음</span>
                                        <i v-for="(s, k) in e.segs" :key="k" class="seg" :class="s.state.toLowerCase()"
                                            :style="{ left: `${pos(s.from)}%`, width: `${pos(s.to) - pos(s.from)}%` }"
                                            :title="`${STATUS_LABEL[s.state]} ${time(s.from)} ~ ${time(s.to)}`"></i>
                                        <i class="now" :style="{ left: `${pos(data.nowMinute)}%` }" :title="time(data.nowMinute)"></i>
                                    </div>
                                    <div class="rate"><b>{{ e.rate ?? '–' }}</b><small v-if="e.rate != null">%</small></div>
                                </div>
                            </div>
                        </Transition>
                    </div>
                </div>
            </MonitorPanel>
        </div>
    </div>
</template>

<script setup>
import { computed } from 'vue';
import MonitorPanel from '@core/Components/Monitor/MonitorPanel.vue';
import MonitorStat from '@core/Components/Monitor/MonitorStat.vue';
import { useMonitorData, STATUS_LABEL, stateCounts } from '@core/Components/Monitor/useMonitorData';
import { useCardPager, useRowPager } from '@core/Components/Monitor/useMonitorPager';

const AXIS = [0, 2, 4, 6, 8, 10, 12, 14, 16, 18, 20, 22, 24];

const data = useMonitorData('status');
const list = computed(() => data.equipments);
const pad = (n) => String(n).padStart(2, '0');
const time = (min) => `${pad(Math.floor(min / 60))}:${pad(min % 60)}`;
const pos = (min) => min / 1440 * 100;
const dur = (m) => m >= 60 ? `${Math.floor(m / 60)}시간 ${m % 60}분` : `${m}분`;

const count = computed(() => stateCounts(list.value));
const share = (n) => list.value.length ? Math.round(n / list.value.length * 100) : 0;
const longestStop = computed(() => {
    const s = list.value.filter(e => e.state === 'STOP' && e.minutes > 0).sort((a, b) => b.minutes - a.minutes)[0];
    return s ? `최장 정지 · ${s.name} ${dur(s.minutes)}` : `전체의 ${share(count.value.STOP)}%`;
});

// 타일 · 띠 장 넘김
const { stage: tileStage, gridStyle: tileGrid, pageNo: tilePage, pages: tilePages, pageItems: tileItems, cycle: tileCycle } = useCardPager(list, { minW: 27, minH: 10.5, gap: 1 });
const { stage: rowStage, rowStyle, pageNo: rowPage, pages: rowPages, pageItems: rowItems, cycle: rowCycle } = useRowPager(list, { minRowVh: 2.6, maxRowVh: 4.5, gapVh: 0.5 });
</script>

<style scoped>
.es { position: absolute; inset: 0; display: flex; flex-direction: column; gap: 1.3vh; padding: 1.3vh; }
.es-stats { flex: 0 0 13vh; display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 1.3vh; }
.es-main { flex: 1; min-height: 0; display: grid; grid-template-rows: 1fr 1.15fr; gap: 1.3vh; }

.es-key { display: flex; align-items: center; gap: 0.5vh; }
.es-key i { width: 1.3vh; height: 1.3vh; border-radius: 0.3vh; margin-left: 0.9vh; }
.es-key i.run { background: var(--m-on); }
.es-key i.idle { background: var(--m-idle); }
.es-key i.stop { background: var(--m-off); }
.es-key i.unknown { background: var(--m-surface-2); border: 1px dashed var(--m-sub); }
.es-pager { display: flex; align-items: center; gap: 0.5vh; margin-left: 1.4vh; }
.es-pager i { width: 0.9vh; height: 0.9vh; border-radius: 50%; background: var(--m-border); transition: width 0.3s, background 0.3s; }
.es-pager i.on { width: 2.2vh; border-radius: 0.5vh; background: var(--m-bar); }
.es-pager b { margin-left: 0.6vh; font-size: 1.4vh; font-weight: 600; color: var(--m-mute); }

/* 설비 타일 */
.es-stage { position: absolute; inset: 0; overflow: hidden; }
.es-tiles { position: absolute; inset: 0; display: grid; }
.es-side-enter-active, .es-side-leave-active, .es-up-enter-active, .es-up-leave-active { transition: transform 0.7s cubic-bezier(0.22, 0.61, 0.36, 1), opacity 0.7s; }
.es-side-enter-from { transform: translateX(100%); opacity: 0.3; }
.es-side-leave-to { transform: translateX(-100%); opacity: 0.3; }
.es-up-enter-from { transform: translateY(100%); opacity: 0.3; }
.es-up-leave-to { transform: translateY(-100%); opacity: 0.3; }
/*   색 · 점 · 깜빡임은 공통 카드( MonitorLayout .m-card — 정상은 차분 · 정지만 빨강으로 꽉 채움 · 12-15 ) · 여기는 크기 · 배치만 */
.es-tile { --card-dot: 1.1vh; min-width: 0; min-height: 0; display: flex; flex-direction: column; justify-content: space-between; padding: 1.1vh 1.3vh; border-radius: 1vh; overflow: hidden; }
.es-tile .top { display: flex; align-items: center; justify-content: space-between; gap: 0.6vh; }
.es-tile .name { font-size: 1.85vh; font-weight: 800; color: var(--card-name); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.es-tile .st { flex: none; font-size: 1.3vh; font-weight: 800; color: var(--card-st); }
.es-tile .bottom { display: flex; align-items: baseline; gap: 0.8vh; min-width: 0; }
.es-tile .bottom .k { font-size: 1.25vh; color: var(--card-mute); }
.es-tile .bottom b { font-size: 2vh; font-weight: 800; color: var(--card-val); font-variant-numeric: tabular-nums; }
.es-tile .bottom b.dur { font-size: 1.7vh; white-space: nowrap; }
.es-tile .bottom .why { font-size: 1.35vh; font-weight: 600; color: var(--card-text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
/*   정지 : 지난 시간을 크게 · 사유는 그 밑 */
.es-tile.stop .bottom { flex-direction: column; align-items: flex-start; gap: 0.1vh; }
.es-tile.stop .bottom b.dur { font-size: 2.6vh; line-height: 1.1; }
.es-tile.stop .bottom .why { max-width: 100%; }

/* 오늘 상태 띠 */
.es-tl { position: absolute; inset: 0; display: flex; flex-direction: column; }
.es-tl-row { display: grid; grid-template-columns: 17vh minmax(0, 1fr) 7vh; align-items: center; gap: 1vh; min-height: 0; }
.es-tl-head { flex: none; height: 2.6vh; padding: 0 3px; font-size: 1.25vh; font-weight: 700; color: var(--m-sub); }
.es-tl-head .axis { position: relative; height: 100%; }
.es-tl-head .axis span { position: absolute; top: 50%; transform: translate(-50%, -50%); font-variant-numeric: tabular-nums; }
.es-tl-head .rate { text-align: right; }
.es-tl-stage { flex: 1; min-height: 0; position: relative; overflow: hidden; }
.es-tl-rows { position: absolute; inset: 0; box-sizing: border-box; display: grid; align-content: start; }
.es-tl-row .name { font-size: 1.5vh; font-weight: 700; color: var(--m-text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.es-tl-row .track { position: relative; height: 100%; border-radius: 0.6vh; background: var(--m-surface-2); border: 1px solid var(--m-border-soft); overflow: hidden; }
.es-tl-row .no-data { position: absolute; inset: 0; display: grid; place-items: center; color: var(--m-sub); font-size: 1.35vh; }
.es-tl-row .seg { position: absolute; top: 0; bottom: 0; }
.es-tl-row .seg.run { background: var(--m-on); }
.es-tl-row .seg.idle { background: color-mix(in srgb, var(--m-idle) 55%, transparent); }
.es-tl-row .seg.stop { background: var(--m-off); }
.es-tl-row .now { position: absolute; top: -2px; bottom: -2px; width: 2px; margin-left: -1px; background: var(--m-now); box-shadow: 0 0 0 1px color-mix(in srgb, var(--m-now) 30%, transparent); }
.es-tl-row .rate { display: flex; align-items: baseline; justify-content: flex-end; gap: 0.2vh; }
.es-tl-row .rate b { font-size: 1.7vh; font-weight: 800; color: var(--m-text); font-variant-numeric: tabular-nums; }
.es-tl-row .rate small { font-size: 1.1vh; color: var(--m-mute); }
</style>
