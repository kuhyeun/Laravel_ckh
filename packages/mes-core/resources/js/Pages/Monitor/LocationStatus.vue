<!-- 위치별 상태정보 ( 모니터링 12006 · 11-30 ) — 「어디에 있는 설비가 지금 어떤가」 · 가운데만 ( 머리 · 아래 · 메뉴 · 밝게 / 어둡게는 MonitorLayout 공통 )
     - 위 : 가동 · 대기 · 정지 대수 · 평균 가동률 · 오늘 생산( 실적 합 )
     - 가운데 : 설비 배치도 ( 설비관리 > [설비 위치 지정] 값 — 1600 × 900 기준 좌표를 판 크기에 맞춰 줄인다 )
         설비 박스 색 = 상태 · 이름 · 상태 / 정지 · 대기는 「n분째」 / 오늘 생산 수량 · 구역 박스( 통로 등 )는 점선
     - 오른쪽 : 정지 · 대기 설비( 오래된 순 · 사유 ) / 오늘 설비별 생산( 많은 순 · 지금 작업 )
     - 배치와 작업지시는 MES, 상태와 오늘 생산량은 SKFI에서 조회한다. -->
<template>
    <div class="ls">
        <!-- 위 : 가동 정보 -->
        <div class="ls-stats">
            <MonitorStat label="가동" :value="count.RUN" unit="대" :sub="`전체의 ${share(count.RUN)}%`" tone="on" />
            <MonitorStat label="대기" :value="count.IDLE" unit="대" :sub="`전체의 ${share(count.IDLE)}%`" tone="idle" />
            <MonitorStat label="정지" :value="count.STOP" unit="대" :sub="longestStop" tone="off" />
            <MonitorStat label="미확인" :value="count.UNKNOWN" unit="대" :sub="`전체의 ${share(count.UNKNOWN)}%`" tone="text" />
            <MonitorStat label="평균 가동률" :value="avgRate ?? '—'" :unit="avgRate == null ? '' : '%'" :sub="`이력 수집 ${measured.length}/${rows.length}대`" tone="accent" />
            <MonitorStat label="오늘 생산" :value="todayQty == null ? '—' : fmtNum(todayQty)" :unit="todayQty == null ? '' : 'EA'" :sub="`SKFI 집계 ${reported.length}/${rows.length}대`" tone="now" />
        </div>

        <div class="ls-main">
            <!-- 가운데 : 배치도 -->
            <MonitorPanel :title="placedCount ? '설비 배치도' : '미배치 설비'" :slide-on="!placedCount && pages > 1" :slide-cycle="cycle">
                <template #sub>{{ placedCount ? `배치 ${placedCount} / ${rows.length}대` : '설비관리에서 설비 위치를 지정하세요.' }}</template>
                <template #right>
                    <span v-if="!placedCount && pages > 1">{{ pageNo + 1 }} / {{ pages }}</span>
                    <span class="ls-key"><i class="run"></i>가동<i class="idle"></i>대기<i class="stop"></i>정지<i class="unknown"></i>미확인</span>
                </template>
                <div ref="stageRef" class="ls-stage">
                    <div v-if="!placedCount" ref="stage" class="ls-grid" :style="gridStyle">
                        <div v-for="r in pageItems" :key="r.id" class="ls-unplaced m-card" :class="r.state.toLowerCase()">
                            <strong>{{ r.name }}</strong>
                            <span class="m-card-st">{{ STATUS_LABEL[r.state] }}</span>
                            <span>{{ r.reason || r.program || r.current?.item || '—' }}</span>
                        </div>
                    </div>
                    <div v-else class="ls-fit" :style="{ width: `${data.width * scale}px`, height: `${data.height * scale}px` }">
                        <div class="ls-canvas" :style="{ width: `${data.width}px`, height: `${data.height}px`, transform: `scale(${scale})` }">
                            <div v-for="(b, k) in zones" :key="`z${k}`" class="zone" :style="boxStyle(b)"><span>{{ b.label }}</span></div>
                            <div v-for="b in equipBoxes" :key="b.equipment_idx" class="eq m-card" :class="b.row.state.toLowerCase()" :style="boxStyle(b)"
                                :title="`${b.row.name} · ${STATUS_LABEL[b.row.state]}${b.row.reason ? ` · ${b.row.reason}` : ''}`">
                                <!-- 설비명 = 블록 정가운데 · 상태 + 오늘 생산 / 지난 시간 = 아래 오른쪽 ( 12-02 ) -->
                                <div class="eq-name"><span class="nm">{{ b.row.name }}</span></div>
                                <div class="eq-bot">
                                    <span class="st m-card-st">{{ STATUS_LABEL[b.row.state] }}</span>
                                    <template v-if="b.row.state === 'RUN' && b.row.production != null"><span class="k">오늘</span><b>{{ fmtNum(b.row.production) }}</b></template>
                                    <b v-else-if="b.row.minutes != null && b.row.state !== 'RUN'" class="dur">{{ dur(b.row.minutes) }}째</b>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </MonitorPanel>

            <!-- 오른쪽 -->
            <div class="ls-side">
                <MonitorPanel title="정지 · 대기 · 미확인" :slide-on="alertPages > 1" :slide-cycle="alertCycle">
                    <template #sub>{{ alerts.length }}대</template>
                    <template v-if="alertPages > 1" #right>{{ alertPage + 1 }} / {{ alertPages }} <MonitorPageArrows @step="alertStep" /></template>
                    <div ref="alertStage" class="ls-list">
                        <div v-for="r in alertItems" :key="r.id" class="al" :class="r.state.toLowerCase()">
                            <span class="dot"></span>
                            <span class="nm" :title="r.name">{{ r.name }}</span>
                            <span class="why" :title="r.reason">{{ r.reason || STATUS_LABEL[r.state] }}</span>
                            <b v-if="r.minutes != null" class="dur">{{ dur(r.minutes) }}</b>
                        </div>
                        <p v-if="!alerts.length" class="ls-none">모든 설비가 가동 중입니다.</p>
                    </div>
                </MonitorPanel>
                <MonitorPanel title="오늘 설비별 생산" :slide-on="productionPages > 1" :slide-cycle="productionCycle">
                    <template #sub>많은 순</template>
                    <template v-if="productionPages > 1" #right>{{ productionPage + 1 }} / {{ productionPages }} <MonitorPageArrows @step="productionStep" /></template>
                    <div ref="productionStage" class="ls-list">
                        <div v-for="r in productionItems" :key="r.id" class="pr">
                            <div class="pr-top">
                                <span class="nm">{{ r.name }}</span>
                                <b class="qty">{{ r.production == null ? '—' : fmtNum(r.production) }}<small v-if="r.production != null"> EA</small></b>
                            </div>
                            <div v-if="r.current || r.program" class="pr-bot">
                                <template v-if="r.current">
                                    <span class="wo">{{ r.current.item || r.current.wo_no }}</span>
                                    <span v-if="r.current.op" class="op">{{ r.current.op }}</span>
                                    <span v-if="r.current.target" class="pct">{{ pct(r.current.qty, r.current.target) }}%</span>
                                </template>
                                <span v-else class="wo mute">{{ r.program }}</span>
                            </div>
                            <div v-if="r.today_runs" class="pr-bot">
                                <span>MES 실적 {{ fmtNum(r.today_qty) }} · {{ r.today_runs }}건</span>
                                <span class="at">{{ r.last_at }}<template v-if="r.operator"> · {{ r.operator }}</template></span>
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
import { ref, computed, onMounted, onBeforeUnmount } from 'vue';
import MonitorPanel from '@core/Components/Monitor/MonitorPanel.vue';
import MonitorPageArrows from '@core/Components/Monitor/MonitorPageArrows.vue';
import MonitorStat from '@core/Components/Monitor/MonitorStat.vue';
import { useMonitorData, STATUS_LABEL, stateCounts } from '@core/Components/Monitor/useMonitorData';
import { useCardPager, useRowPager } from '@core/Components/Monitor/useMonitorPager';
import { fmtNum } from '@core/Utils/format';

const data = useMonitorData('location');
const rows = computed(() => data.equipments);
const { stage, gridStyle, pageNo, pages, pageItems, cycle } = useCardPager(rows, { minW: 32, minH: 14 });
const rowOf = computed(() => Object.fromEntries(rows.value.filter(r => r.equipment_idx != null).map(r => [r.equipment_idx, r])));
const zones      = computed(() => data.boxes.filter(b => b.kind === 'ZONE'));
const equipBoxes = computed(() => data.boxes.filter(b => b.kind === 'EQUIP' && rowOf.value[b.equipment_idx]).map(b => ({ ...b, row: rowOf.value[b.equipment_idx] })));
const placedCount = computed(() => equipBoxes.value.length);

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
const { stage: alertStage, pageItems: alertItems, pages: alertPages, pageNo: alertPage, cycle: alertCycle, step: alertStep }
    = useRowPager(alerts, { minRowVh: 4.5, gapVh: 0.8, padY: 0 });
const productionHeight = computed(() => rows.value.some(r => r.today_runs) ? 10.5 : rows.value.some(r => r.current || r.program) ? 8 : 5.5);
const { stage: productionStage, pageItems: productionItems, pages: productionPages, pageNo: productionPage, cycle: productionCycle, step: productionStep }
    = useRowPager(producing, { minRowVh: productionHeight, gapVh: 0.8, padY: 0 });

// 배치도 크기 ( 판에 맞춰 )
const stageRef = ref(null);
const scale    = ref(0.5);
function fit() {
    const el = stageRef.value;
    if (!el) return;
    scale.value = Math.max(0.1, Math.min(el.clientWidth / data.width, el.clientHeight / data.height));
}
const boxStyle = (b) => ({ left: `${b.x}px`, top: `${b.y}px`, width: `${b.w}px`, height: `${b.h}px` });

let ro = null;
onMounted(() => {
    ro = new ResizeObserver(fit);
    if (stageRef.value) ro.observe(stageRef.value);
});
onBeforeUnmount(() => ro?.disconnect());
</script>

<style scoped>
.ls { position: absolute; inset: 0; display: flex; flex-direction: column; gap: 1.3vh; padding: 1.3vh; }
.ls-stats { flex: 0 0 13vh; display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 1.3vh; }
.ls-main { flex: 1; min-height: 0; display: grid; grid-template-columns: minmax(0, 1fr) 46vh; gap: 1.3vh; }
.ls-side { min-height: 0; display: grid; grid-template-rows: 1fr 1.25fr; gap: 1.3vh; }

.ls-key { display: flex; align-items: center; gap: 0.5vh; }
.ls-key i { width: 1.3vh; height: 1.3vh; border-radius: 0.3vh; margin-left: 0.9vh; }
.ls-key i.run { background: var(--m-on); }
.ls-key i.idle { background: var(--m-idle); }
.ls-key i.stop { background: var(--m-off); }
.ls-key i.unknown { border: 1px dashed var(--m-sub); }

/* 배치도 */
.ls-stage { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; overflow: hidden; }
.ls-fit { position: relative; flex: none; }
.ls-canvas { position: absolute; left: 0; top: 0; transform-origin: top left; border-radius: 12px; background-color: var(--m-surface-2);
    background-image: linear-gradient(to right, var(--m-border-soft) 1px, transparent 1px), linear-gradient(to bottom, var(--m-border-soft) 1px, transparent 1px);
    background-size: 40px 40px; border: 1px solid var(--m-border); }
.ls-grid { position: absolute; inset: 0; display: grid; }
.ls-unplaced { display: grid; place-content: center; text-align: center; border-radius: 1vh; gap: 0.8vh; padding: 1vh; font-size: 1.8vh; color: var(--card-text); overflow: hidden; }
.ls-unplaced strong { font-size: 2.4vh; color: var(--card-name); }
.ls-unplaced .m-card-st { color: var(--card-st); font-weight: 700; }
.ls-unplaced > * { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

.zone { position: absolute; display: flex; align-items: center; justify-content: center; border: 2px dashed var(--m-border); border-radius: 10px; background: color-mix(in srgb, var(--m-mute) 8%, transparent); }
.zone span { font-size: 28px; font-weight: 700; color: var(--m-mute); text-align: center; }   /* 좁은 통로에서 줄이 나뉘어도 가운데 ( 12-02 ) */

/* 설비 블록 ( 12-02 ) — 설비명은 블록 정가운데( 위아래 · 좌우 ) · 상태 배지 + 오늘 생산 / 지난 시간은 아래 왼쪽 한 줄 */
/*   색 · 점 · 깜빡임은 공통 카드( MonitorLayout .m-card — 정상은 차분 · 정지만 빨강으로 꽉 채움 · 12-15 ) · 바탕 격자와 섞이지 않게 가동은 흰 판 + 그림자 */
.eq { --card-bw: 2px; --card-dot: 14px; --card-pulse: 8px; --card-bg: var(--m-surface); position: absolute; border-radius: 10px; box-shadow: var(--m-shadow); overflow: hidden; }
/* 판이 줄어 그려지므로( 보통 0.5 ~ 0.7 배 ) 글자를 크게 */
.eq-name { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; padding: 0 8px; text-align: center; }
/*   설비명이 길면 줄을 나눈다 ( 12-04 · 전에는 한 줄 + 「…」 ) — 낱말 단위( keep-all ) · 띄어쓰기 없는 긴 이름은 아무 데서나 · 최대 5줄 ( 좁고 긴 블록 ) */
.eq-name .nm { max-width: 100%; font-size: 28px; font-weight: 800; line-height: 1.15; color: var(--card-name);
    word-break: keep-all; overflow-wrap: anywhere; display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: 5; line-clamp: 5; overflow: hidden; }
.eq-bot { position: absolute; left: 6px; right: 8px; bottom: 6px; display: flex; align-items: center; justify-content: flex-end; flex-wrap: wrap; gap: 2px 6px; white-space: nowrap; }   /* 아래 오른쪽 ( 12-02 ) */
.eq-bot .st { flex: none; font-size: 18px; font-weight: 800; line-height: 1.3; color: var(--card-st); }
.eq-bot .k { font-size: 18px; color: var(--card-mute); }
.eq-bot b { font-size: 32px; font-weight: 800; color: var(--card-val); font-variant-numeric: tabular-nums; }
.eq-bot b.dur { font-size: 24px; }
.eq.stop .eq-bot b.dur { font-size: 32px; }   /* 정지 : 지난 시간을 크게 */

/* 오른쪽 목록 */
.ls-list { position: absolute; inset: 0; overflow: auto; display: flex; flex-direction: column; gap: 0.8vh; }
.ls-none { margin: auto; font-size: 1.6vh; color: var(--m-mute); }
.al { --c: var(--m-idle); flex: none; display: grid; grid-template-columns: 1.2vh minmax(0, 1.35fr) minmax(0, 1fr) auto; align-items: center; gap: 1vh; padding: 0.8vh 1.1vh; border-radius: 0.9vh; background: var(--m-surface-2); border: 1px solid var(--m-border-soft); }
.al.stop { --c: var(--m-off); background: var(--m-off-soft); }
.al.unknown { --c: var(--m-sub); }
.al .dot { width: 1.2vh; height: 1.2vh; border-radius: 50%; background: var(--c); }
.al .nm { font-size: 1.7vh; font-weight: 800; color: var(--m-text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.al .why { font-size: 1.4vh; color: var(--m-text-2); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.al .dur { font-size: 1.6vh; font-weight: 800; color: var(--c); font-variant-numeric: tabular-nums; }
.al.stop .dur { color: var(--m-off-text); }
.pr { flex: none; padding: 0.9vh 1.1vh; border-radius: 0.9vh; background: var(--m-surface-2); border: 1px solid var(--m-border-soft); }
.pr-top { display: flex; align-items: baseline; justify-content: space-between; gap: 1vh; }
.pr-top .nm { font-size: 1.7vh; font-weight: 800; color: var(--m-text); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.pr-top .qty { font-size: 2.1vh; font-weight: 800; color: var(--m-on-text); font-variant-numeric: tabular-nums; }
.pr-top .qty small { font-size: 1.2vh; font-weight: 600; color: var(--m-mute); }
.pr-bot { margin-top: 0.3vh; display: flex; align-items: center; gap: 0.8vh; font-size: 1.35vh; color: var(--m-text-2); min-width: 0; }
.pr-bot .wo { min-width: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.pr-bot .wo.mute { color: var(--m-mute); }
.pr-bot .op { flex: none; padding: 0 0.6vh; border-radius: 0.4vh; background: var(--m-surface); color: var(--m-sub); }
.pr-bot .pct { flex: none; font-weight: 800; color: var(--m-accent); }
.pr-bot .at { flex: none; margin-left: auto; color: var(--m-mute); font-variant-numeric: tabular-nums; }
</style>
