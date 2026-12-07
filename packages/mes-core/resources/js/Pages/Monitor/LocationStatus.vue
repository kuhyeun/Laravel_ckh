<!-- 위치별 상태정보 ( 모니터링 12006 · 11-30 ) — 「어디에 있는 설비가 지금 어떤가」 · 가운데만 ( 머리 · 아래 · 메뉴 · 밝게 / 어둡게는 MonitorLayout 공통 )
     - 위 : 가동 · 대기 · 정지 대수 · 평균 가동률 · 오늘 생산( 실적 합 )
     - 가운데 : 설비 배치도 ( 설비관리 > [설비 위치 지정] 값 — 1600 × 900 기준 좌표를 판 크기에 맞춰 줄인다 )
         설비 박스 색 = 상태 · 이름 · 상태 / 정지 · 대기는 「n분째」 / 오늘 생산 수량 · 구역 박스( 통로 등 )는 점선
     - 오른쪽 : 정지 · 대기 설비( 오래된 순 · 사유 ) / 오늘 설비별 생산( 많은 순 · 지금 작업 )
     - 데이터 : 배치 · 오늘 실적 · 지금 작업 = 서버( MonitorLocationController ) · 1분마다 다시 읽음
       가동 · 대기 · 정지 상태 = 아직 예시( equipmentStatusMock — 설비 상태 입력 · PLC 연동 뒤 바꾼다 ) -->
<template>
    <div class="ls">
        <!-- 위 : 가동 정보 -->
        <div class="ls-stats">
            <MonitorStat label="가동" :value="count.RUN" unit="대" :sub="`전체의 ${share(count.RUN)}%`" tone="on" />
            <MonitorStat label="대기" :value="count.IDLE" unit="대" :sub="`전체의 ${share(count.IDLE)}%`" tone="idle" />
            <MonitorStat label="정지" :value="count.STOP" unit="대" :sub="longestStop" tone="off" />
            <MonitorStat label="평균 가동률" :value="avgRate" unit="%" :sub="`설비 ${rows.length}대 · 06시부터`" tone="accent" />
            <MonitorStat label="오늘 생산" :value="fmtNum(todayQty)" unit="" :sub="`실적 ${todayRuns}건 · ${data.now || ''} 기준`" tone="now" />
        </div>

        <div class="ls-main">
            <!-- 가운데 : 배치도 -->
            <MonitorPanel title="설비 배치도">
                <template #sub>배치 {{ placedCount }} / {{ rows.length }}대</template>
                <template #right><span class="ls-key"><i class="run"></i>가동<i class="idle"></i>대기<i class="stop"></i>정지</span></template>
                <div ref="stageRef" class="ls-stage">
                    <p v-if="loaded && !placedCount" class="ls-empty">배치된 설비가 없습니다.<br><small>설비관리 › [설비 위치 지정] 에서 설비 위치를 정하세요.</small></p>
                    <div v-else class="ls-fit" :style="{ width: `${data.width * scale}px`, height: `${data.height * scale}px` }">
                        <div class="ls-canvas" :style="{ width: `${data.width}px`, height: `${data.height}px`, transform: `scale(${scale})` }">
                            <div v-for="(b, k) in zones" :key="`z${k}`" class="zone" :style="boxStyle(b)"><span>{{ b.label }}</span></div>
                            <div v-for="b in equipBoxes" :key="b.equipment_idx" class="eq" :class="b.row.state.toLowerCase()" :style="boxStyle(b)"
                                :title="`${b.row.name} · ${STATUS_LABEL[b.row.state]}${b.row.reason ? ` · ${b.row.reason}` : ''}`">
                                <!-- 설비명 = 블록 정가운데 · 상태 + 오늘 생산 / 지난 시간 = 아래 오른쪽 ( 12-02 ) -->
                                <div class="eq-name"><span class="nm">{{ b.row.name }}</span></div>
                                <div class="eq-bot">
                                    <span class="st">{{ STATUS_LABEL[b.row.state] }}</span>
                                    <template v-if="b.row.state === 'RUN'"><span class="k">오늘</span><b>{{ fmtNum(b.row.today_qty) }}</b></template>
                                    <template v-else><b class="dur">{{ dur(b.row.minutes) }}째</b></template>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </MonitorPanel>

            <!-- 오른쪽 -->
            <div class="ls-side">
                <MonitorPanel title="정지 · 대기 설비">
                    <template #sub>{{ alerts.length }}대</template>
                    <div class="ls-list">
                        <div v-for="r in alerts" :key="r.equipment_idx" class="al" :class="r.state.toLowerCase()">
                            <span class="dot"></span>
                            <span class="nm">{{ r.name }}</span>
                            <span class="why">{{ r.reason || `${r.since} 부터` }}</span>
                            <b class="dur">{{ dur(r.minutes) }}</b>
                        </div>
                        <p v-if="!alerts.length" class="ls-none">모든 설비가 가동 중입니다.</p>
                    </div>
                </MonitorPanel>
                <MonitorPanel title="오늘 설비별 생산">
                    <template #sub>많은 순</template>
                    <div class="ls-list">
                        <div v-for="r in producing" :key="r.equipment_idx" class="pr">
                            <div class="pr-top">
                                <span class="nm">{{ r.name }}</span>
                                <b class="qty">{{ fmtNum(r.today_qty) }}<small v-if="r.current?.unit"> {{ r.current.unit }}</small></b>
                            </div>
                            <div class="pr-bot">
                                <template v-if="r.current">
                                    <span class="wo">{{ r.current.item || r.current.wo_no }}</span>
                                    <span v-if="r.current.op" class="op">{{ r.current.op }}</span>
                                    <span v-if="r.current.target" class="pct">{{ pct(r.current.qty, r.current.target) }}%</span>
                                </template>
                                <span v-else class="wo mute">지금 작업 없음</span>
                                <span v-if="r.last_at" class="at">{{ r.last_at }}<template v-if="r.operator"> · {{ r.operator }}</template></span>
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
import { ref, reactive, computed, onMounted, onBeforeUnmount, nextTick } from 'vue';
import { route } from 'ziggy-js';
import MonitorPanel from '@core/Components/Monitor/MonitorPanel.vue';
import MonitorStat from '@core/Components/Monitor/MonitorStat.vue';
import { equipmentStatusMock, STATUS_LABEL } from '@core/Components/Monitor/monitorScreensMock';
import { fmtNum } from '@core/Utils/format';

const data   = reactive({ width: 1600, height: 900, equipments: [], boxes: [], stats: {}, now: '' });
const loaded = ref(false);

async function load() {
    try {
        const { data: d } = await window.axios.get(route('production.monitor.location'));
        Object.assign(data, d);
    } catch (e) { /* 모니터링 — 다음 주기에 다시 */ }
    finally { loaded.value = true; nextTick(fit); }
}

// 설비 한 대 = 실제( 이름 · 오늘 실적 · 지금 작업 ) + 상태( 예시 )
const rows = computed(() => {
    const mock = equipmentStatusMock(data.equipments.map(e => e.equipment_name));
    return data.equipments.map((e, i) => ({ ...e, ...mock[i], name: e.equipment_name, ...(data.stats[e.equipment_idx] ?? {}) }));
});
const rowOf      = computed(() => Object.fromEntries(rows.value.map(r => [r.equipment_idx, r])));
const zones      = computed(() => data.boxes.filter(b => b.kind === 'ZONE'));
const equipBoxes = computed(() => data.boxes.filter(b => b.kind === 'EQUIP' && rowOf.value[b.equipment_idx]).map(b => ({ ...b, row: rowOf.value[b.equipment_idx] })));
const placedCount = computed(() => equipBoxes.value.length);

const count = computed(() => ['RUN', 'IDLE', 'STOP'].reduce((o, s) => ({ ...o, [s]: rows.value.filter(r => r.state === s).length }), {}));
const share = (n) => rows.value.length ? Math.round(n / rows.value.length * 100) : 0;
const avgRate = computed(() => rows.value.length ? Math.round(rows.value.reduce((s, r) => s + (r.rate ?? 0), 0) / rows.value.length) : 0);
const todayQty  = computed(() => rows.value.reduce((s, r) => s + (r.today_qty ?? 0), 0));
const todayRuns = computed(() => rows.value.reduce((s, r) => s + (r.today_runs ?? 0), 0));
const dur = (m) => m >= 60 ? `${Math.floor(m / 60)}시간 ${m % 60}분` : `${m}분`;
const pct = (a, b) => b > 0 ? Math.min(100, Math.round(a / b * 100)) : 0;
const longestStop = computed(() => {
    const s = rows.value.filter(r => r.state === 'STOP').sort((a, b) => b.minutes - a.minutes)[0];
    return s ? `가장 오래 : ${s.name} ${dur(s.minutes)}` : '정지 설비 없음';
});
const alerts    = computed(() => rows.value.filter(r => r.state !== 'RUN').sort((a, b) => (a.state === 'STOP' ? 0 : 1) - (b.state === 'STOP' ? 0 : 1) || b.minutes - a.minutes));
const producing = computed(() => rows.value.filter(r => r.today_qty > 0 || r.running).sort((a, b) => b.today_qty - a.today_qty));

// 배치도 크기 ( 판에 맞춰 )
const stageRef = ref(null);
const scale    = ref(0.5);
function fit() {
    const el = stageRef.value;
    if (!el) return;
    scale.value = Math.max(0.1, Math.min(el.clientWidth / data.width, el.clientHeight / data.height));
}
const boxStyle = (b) => ({ left: `${b.x}px`, top: `${b.y}px`, width: `${b.w}px`, height: `${b.h}px` });

let timer = null, ro = null;
onMounted(() => {
    load();
    timer = setInterval(load, 60000);   // 1분마다
    ro = new ResizeObserver(fit);
    if (stageRef.value) ro.observe(stageRef.value);
});
onBeforeUnmount(() => { clearInterval(timer); ro?.disconnect(); });
</script>

<style scoped>
.ls { position: absolute; inset: 0; display: flex; flex-direction: column; gap: 1.3vh; padding: 1.3vh; }
.ls-stats { flex: 0 0 13vh; display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 1.3vh; }
.ls-main { flex: 1; min-height: 0; display: grid; grid-template-columns: minmax(0, 1fr) 46vh; gap: 1.3vh; }
.ls-side { min-height: 0; display: grid; grid-template-rows: 1fr 1.25fr; gap: 1.3vh; }

.ls-key { display: flex; align-items: center; gap: 0.5vh; }
.ls-key i { width: 1.3vh; height: 1.3vh; border-radius: 0.3vh; margin-left: 0.9vh; }
.ls-key i.run { background: var(--m-on); }
.ls-key i.idle { background: var(--m-idle); }
.ls-key i.stop { background: var(--m-off); }

/* 배치도 */
.ls-stage { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; overflow: hidden; }
.ls-fit { position: relative; flex: none; }
.ls-canvas { position: absolute; left: 0; top: 0; transform-origin: top left; border-radius: 12px; background-color: var(--m-surface-2);
    background-image: linear-gradient(to right, var(--m-border-soft) 1px, transparent 1px), linear-gradient(to bottom, var(--m-border-soft) 1px, transparent 1px);
    background-size: 40px 40px; border: 1px solid var(--m-border); }
.ls-empty { text-align: center; font-size: 2.2vh; font-weight: 700; color: var(--m-sub); line-height: 1.6; }
.ls-empty small { font-size: 1.6vh; font-weight: 500; color: var(--m-mute); }

.zone { position: absolute; display: flex; align-items: center; justify-content: center; border: 2px dashed var(--m-border); border-radius: 10px; background: color-mix(in srgb, var(--m-mute) 8%, transparent); }
.zone span { font-size: 28px; font-weight: 700; color: var(--m-mute); text-align: center; }   /* 좁은 통로에서 줄이 나뉘어도 가운데 ( 12-02 ) */

/* 설비 블록 ( 12-02 ) — 설비명은 블록 정가운데( 위아래 · 좌우 ) · 상태 배지 + 오늘 생산 / 지난 시간은 아래 왼쪽 한 줄 */
.eq { --c: var(--m-on); --soft: var(--m-on-soft); --t: var(--m-on-text); position: absolute;
    border-radius: 10px; background: var(--soft); border: 2px solid color-mix(in srgb, var(--c) 55%, transparent); border-left-width: 8px; border-left-color: var(--c); overflow: hidden; }
.eq.idle { --c: var(--m-idle); --soft: var(--m-idle-soft); --t: var(--m-sub); }
.eq.stop { --c: var(--m-off); --soft: var(--m-off-soft); --t: var(--m-off-text); animation: ls-alert 2s ease-in-out infinite; }
@keyframes ls-alert { 50% { box-shadow: 0 0 0 6px color-mix(in srgb, var(--m-off) 35%, transparent); } }
/* 판이 줄어 그려지므로( 보통 0.5 ~ 0.7 배 ) 글자를 크게 */
.eq-name { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; padding: 0 8px; text-align: center; }
/*   설비명이 길면 줄을 나눈다 ( 12-04 · 전에는 한 줄 + 「…」 ) — 낱말 단위( keep-all ) · 띄어쓰기 없는 긴 이름은 아무 데서나 · 최대 5줄 ( 좁고 긴 블록 ) */
.eq-name .nm { max-width: 100%; font-size: 28px; font-weight: 800; line-height: 1.15; color: var(--m-text);
    word-break: keep-all; overflow-wrap: anywhere; display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: 5; line-clamp: 5; overflow: hidden; }
.eq-bot { position: absolute; left: 6px; right: 8px; bottom: 6px; display: flex; align-items: center; justify-content: flex-end; flex-wrap: wrap; gap: 2px 6px; white-space: nowrap; }   /* 아래 오른쪽 ( 12-02 ) */
.eq-bot .st { flex: none; padding: 1px 10px; border-radius: 999px; font-size: 18px; font-weight: 800; line-height: 1.3; color: var(--t); background: color-mix(in srgb, var(--c) 18%, transparent); }
.eq-bot .k { font-size: 18px; color: var(--m-mute); }
.eq-bot b { font-size: 32px; font-weight: 800; color: var(--t); font-variant-numeric: tabular-nums; }
.eq-bot b.dur { font-size: 24px; }

/* 오른쪽 목록 */
.ls-list { position: absolute; inset: 0; overflow: hidden; display: flex; flex-direction: column; gap: 0.8vh; }
.ls-none { margin: auto; font-size: 1.6vh; color: var(--m-mute); }
.al { --c: var(--m-idle); flex: none; display: grid; grid-template-columns: 1.2vh minmax(0, 0.9fr) minmax(0, 1.1fr) auto; align-items: center; gap: 1vh; padding: 0.9vh 1.1vh; border-radius: 0.9vh; background: var(--m-surface-2); border: 1px solid var(--m-border-soft); }
.al.stop { --c: var(--m-off); background: var(--m-off-soft); }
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
