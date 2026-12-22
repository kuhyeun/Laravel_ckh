<!-- KPI 판 · 새 모양 ( 12-22 · KPI 6개 공통 ) — 예시 데이터( kpiMock ) 그대로
     - KPI 마다 몇 칸을 바꿔 끼운다 ( VIEWS ) — 기본 = 시간당생산량 모양
         설비가동률 · 납기준수율 : 나눠 보기 = 가로 진행 막대( 목표 눈금 ) · 납기준수율 보조 숫자 = 납기 내 / 지연
         공정불량률 : 불량 유형별 = 파레토( 비중 막대 + 누적 % 선 · 축 하나 0 ~ 100% )
         제조리드타임 : 도넛 대신 공정별 소요 띠( 가장 긴 공정 강조 ) · 막대에 가장 긴 값 점
         위험작업 건수 : 추이 = 막대 · 달성률 대신 「목표 n건 이하 · 여유 / 초과」 · 게이지 대신 「무사고 n일째」
     - 바탕 옅은 회청 · 카드 흰색 둥근 모서리 · 테두리 없이 옅은 그림자 · 숫자는 크게
     - 1줄 : 추이( 부드러운 곡선 + 옅은 면적 · 목표 점선 · 마우스를 올리면 흰 카드 ) | 이번 기간( 큰 숫자 · 스파크라인 · 지난 기간 대비 ) + 목표 달성률( 큰 % · 막대 · 현재 / 목표 )
     - 2줄 : 게이지( 미달 · 주의 · 달성 구간 · 바늘 ) | 보조 숫자 둘 | 구성 도넛 ( 가운데 합계 · 점 범례 )   ( 상위 3 메달 카드는 12-22 뺌 )
     - 3줄 : 나눠 보기 탭 · 막대( 나쁜 순 10개까지 — 많으면 「외 n개」 · 목표 미달 = 파랑 강조 · 목표 점선 ) | 표
     - 목표 달성 / 미달 · 좋아짐 / 나빠짐은 아이콘 + 글자로 ( 색만으로 알리지 않는다 ) -->
<template>
    <div class="kd flex flex-col flex-1 min-h-0 overflow-auto -m-1 p-4 rounded-xl text-gray-800 antialiased">
        <!-- 예시 안내 · 거르기 -->
        <!-- 스크롤해도 위에 붙어 있다 ( 12-22 ) — 판 여백( p-4 )만큼 넓혀 바탕을 덮는다 · -top-4 : 붙는 자리가 여백 안쪽이라 그 위 16px 로 내용이 비쳐 올라왔다 -->
        <div class="kd-filter sticky -top-4 z-20 -mx-4 -mt-4 px-4 pt-4 pb-3 mb-1 flex flex-wrap items-center gap-2 shrink-0">
            <span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full bg-amber-100 text-amber-900 text-xs font-semibold" :title="`계산 : ${def.formula}\n데이터 : ${def.source}`">
                <InformationCircleIcon class="w-4 h-4" />예시 데이터 ( 숫자 · 이름은 가상 )
            </span>
            <span class="text-xs text-gray-500 truncate max-w-[42vw]" :title="def.formula">계산 · {{ def.formula }}</span>
            <span class="flex-1"></span>
            <span class="text-xs text-gray-500">보기</span>
            <div class="inline-flex p-0.5 rounded-lg bg-white shadow-sm">
                <button v-for="u in UNITS" :key="u.value" type="button" class="px-3 h-8 rounded-md text-sm cursor-pointer"
                    :class="unit === u.value ? 'bg-blue-600 text-white font-semibold' : 'text-gray-600 hover:bg-gray-100'" @click="unit = u.value">{{ u.label }}</button>
            </div>
            <span class="ml-1 text-xs text-gray-500">기간</span>
            <BaseSelect v-if="unit !== 'MONTH'" v-model="month" :options="months" class="w-36" />
            <BaseSelect v-else v-model="year" :options="years" class="w-36" />
        </div>

        <!-- 1줄 : 추이 | 이번 기간 · 달성률 -->
        <div class="grid grid-cols-12 gap-4 mb-4 shrink-0">
            <!-- 추이 -->
            <div class="kd-card col-span-8 h-[300px] flex flex-col">
                <div class="flex items-baseline gap-2">
                    <span class="kd-title">{{ def.title }} 추이</span>
                    <span class="text-xs text-gray-400">{{ def.unit }} · {{ unitLabel }} · {{ period.title }}<template v-if="period.range"> ( {{ period.range }} )</template></span>
                    <span class="flex-1"></span>
                    <span class="kd-key"><i class="kd-dot" :style="{ background: C.blue }"></i>실적</span>
                    <span v-if="showTarget" class="kd-key"><i class="kd-dash"></i>목표 {{ show(def.target) }}</span>
                </div>
                <div class="relative flex-1 min-h-0 mt-2">
                    <Bar v-if="view.trend === 'bar'" :data="trendBarData" :options="trendOptions" :plugins="[hoverLine]" />
                    <Line v-else :data="trendData" :options="trendOptions" :plugins="[hoverLine]" />
                    <!-- 마우스를 올린 칸 ( 흰 카드 ) -->
                    <div v-if="tipState.show" class="kd-tip" :style="{ left: `${tipState.left}px`, top: `${tipState.top}px` }">
                        <p class="text-sm text-gray-500 mb-1.5">{{ tipState.title }}</p>
                        <div v-for="r in tipState.rows" :key="r.label" class="flex items-center gap-2 py-0.5">
                            <i class="w-1 h-7 rounded-full" :style="{ background: r.color }"></i>
                            <div class="leading-tight">
                                <p class="text-[11px] text-gray-400">{{ r.label }}</p>
                                <p class="text-lg font-semibold tabular-nums">{{ r.value }}</p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-span-4 flex flex-col gap-4 h-[300px]">
                <!-- 이번 기간 -->
                <div class="kd-card flex-1 flex flex-col !py-3.5">
                    <p class="kd-title truncate">{{ periodLabel }} <span v-if="period.range" class="font-normal text-gray-400">· {{ period.range }}</span></p>
                    <div class="flex items-end gap-3 mt-1">
                        <p class="text-[34px] leading-none font-bold tabular-nums tracking-tight whitespace-nowrap">{{ show(current) }}<span class="ml-1.5 text-sm font-medium text-gray-400">{{ def.unit }}</span></p>
                        <div class="flex-1 h-10 min-w-0"><Line :data="sparkData" :options="sparkOptions" /></div>
                    </div>
                    <p v-if="diffPct !== null" class="mt-auto flex items-center gap-1 text-xs tabular-nums">
                        <span class="text-gray-500">{{ prevLabel }} 대비</span>
                        <span class="inline-flex items-center gap-0.5 text-sm font-semibold" :class="diffGood ? 'text-green-700' : diffPct === 0 ? 'text-gray-500' : 'text-red-600'">
                            <component :is="diffPct > 0 ? ArrowUpIcon : diffPct < 0 ? ArrowDownIcon : MinusIcon" class="w-3.5 h-3.5" />{{ Math.abs(diffPct).toFixed(1) }}%
                            <span class="text-xs font-normal">{{ diffPct === 0 ? '같음' : diffGood ? '좋아짐' : '나빠짐' }}</span>
                        </span>
                    </p>
                </div>
                <!-- 목표 대비 ( 위험작업 — 건수는 달성률 % 가 어색하다 ) -->
                <div v-if="view.top === 'budget'" class="kd-card flex-1 flex flex-col !py-3.5">
                    <p class="kd-title">목표 대비 <span class="font-normal text-gray-400">· {{ periodLabel }}</span></p>
                    <p class="mt-1 text-[34px] leading-none font-bold tabular-nums tracking-tight">{{ show(current) }}<span class="ml-1 text-base font-medium text-gray-400">/ {{ show(def.target) }} {{ def.unit }}</span></p>
                    <div class="mt-auto h-2.5 rounded-full bg-blue-50 overflow-hidden"><i class="block h-full rounded-full" :style="{ width: `${budgetPct}%`, background: meets(current) ? C.blue : ZONE.bad }"></i></div>
                    <p class="mt-1.5 flex items-center gap-1 text-xs tabular-nums" :class="meets(current) ? 'text-green-700' : 'text-red-600'">
                        <component :is="meets(current) ? CheckCircleIcon : ExclamationTriangleIcon" class="w-3.5 h-3.5" />
                        목표 {{ show(def.target) }}{{ def.unit }} 이하 · {{ meets(current) ? `여유 ${show(budgetLeft)}${def.unit}` : `초과 ${show(-budgetLeft)}${def.unit}` }}
                    </p>
                </div>
                <!-- 목표 달성률 -->
                <div v-else class="kd-card flex-1 flex flex-col !py-3.5">
                    <p class="kd-title">목표 달성률 <span class="font-normal text-gray-400">· {{ periodLabel }}</span></p>
                    <p class="mt-1 text-[34px] leading-none font-bold tabular-nums tracking-tight">{{ achieve === null ? '—' : `${achieve.toFixed(1)}%` }}</p>
                    <div class="mt-auto h-2.5 rounded-full bg-blue-50 overflow-hidden"><i class="block h-full rounded-full" :style="{ width: `${Math.min(100, achieve ?? 0)}%`, background: C.blue }"></i></div>
                    <p class="mt-1.5 text-xs text-gray-500 tabular-nums">
                        <span class="font-semibold" :style="{ color: C.blue }">현재 {{ show(current) }}</span>
                        <span class="mx-1.5 text-gray-300">|</span>목표 {{ show(def.target) }} {{ def.unit }} {{ def.better === 'low' ? '이하' : '이상' }}
                    </p>
                </div>
            </div>
        </div>

        <!-- 2줄 : 게이지 | 보조 숫자 | 구성 -->
        <div class="grid grid-cols-12 gap-4 mb-4 shrink-0">
            <!-- 무사고 일수 ( 위험작업 ) -->
            <div v-if="view.mid === 'safe'" class="kd-card col-span-4 h-[240px] flex flex-col">
                <p class="kd-title">무사고 <span class="font-normal text-gray-400">· 오늘 기준</span></p>
                <div class="flex-1 flex flex-col items-center justify-center">
                    <ShieldCheckIcon class="w-9 h-9" :style="{ color: quiet.days >= 30 ? ZONE.good : C.blue }" />
                    <p class="mt-1 text-[52px] leading-none font-bold tabular-nums">{{ quiet.days }}<span class="ml-1 text-lg font-semibold text-gray-500">일째</span></p>
                    <p class="mt-2 text-xs text-gray-500">{{ quiet.last ? `마지막 발생 ${quiet.last}` : '2년 안에 발생 없음' }}<template v-if="quiet.days === 0"> · 오늘 발생</template></p>
                </div>
            </div>
            <!-- 게이지 -->
            <div v-else class="kd-card col-span-4 h-[240px] flex flex-col">
                <p class="kd-title">이번 값 위치 <span class="font-normal text-gray-400">· {{ periodLabel }}</span></p>
                <div class="relative flex-1 min-h-0 mt-2">
                    <Doughnut :data="gaugeData" :options="gaugeOptions" :plugins="[needle]" />
                    <div class="absolute inset-x-0 bottom-3 text-center pointer-events-none">
                        <p class="text-xs text-gray-400">{{ def.unit }}</p>
                        <p class="text-4xl font-bold tabular-nums leading-tight">{{ show(current) }}</p>
                    </div>
                </div>
                <div class="flex justify-center gap-3 text-[11px] text-gray-500">
                    <span v-for="z in gaugeZones" :key="z.label" class="kd-key"><i class="kd-dot" :style="{ background: z.color }"></i>{{ z.label }} {{ z.range }}</span>
                </div>
            </div>
            <div class="col-span-3 flex flex-col gap-4 h-[240px]">
                <div v-for="s in subStats" :key="s.label" class="kd-card flex-1 flex flex-col justify-center">
                    <p class="kd-title truncate">{{ s.label }} <span class="font-normal text-gray-400">· {{ periodLabel }}</span></p>
                    <p class="mt-1 text-[32px] leading-none font-bold tabular-nums truncate" :class="s.danger ? 'text-red-600' : ''" :style="{ color: s.accent ? C.blue : undefined }">{{ s.value }}<span class="ml-1.5 text-sm font-medium text-gray-400">{{ s.unit }}</span></p>
                </div>
            </div>
            <!-- 공정별 소요 띠 ( 제조리드타임 ) — 길이 = 그 공정 평균 소요 · 합 = 이번 기간 리드타임 -->
            <div v-if="view.compo === 'flow'" class="kd-card col-span-5 h-[240px] flex flex-col">
                <p class="kd-title">공정별 소요 <span class="font-normal text-gray-400">· {{ periodLabel }} · 합 {{ show(current) }}{{ def.unit }}</span></p>
                <div class="flex-1 flex flex-col justify-center">
                    <div class="flex h-9 gap-[2px] rounded-lg overflow-hidden">
                        <div v-for="(f, i) in flowRows" :key="f.name" class="h-full" :style="{ width: `${f.pct}%`, background: i === flowLongest ? C.orange : (i % 2 ? '#7fb0ea' : C.blue) }" :title="`${f.name} ${show(f.days)}${def.unit} · ${f.pct}%`"></div>
                    </div>
                    <div class="mt-3 grid grid-cols-3 gap-x-4 gap-y-1.5 text-xs">
                        <div v-for="(f, i) in flowRows" :key="f.name" class="flex items-center gap-1.5 min-w-0">
                            <i class="kd-dot shrink-0" :style="{ background: i === flowLongest ? C.orange : (i % 2 ? '#7fb0ea' : C.blue) }"></i>
                            <span class="truncate text-gray-600" :title="f.name">{{ f.name }}</span>
                            <span class="ml-auto tabular-nums font-semibold">{{ show(f.days) }}</span>
                        </div>
                    </div>
                    <p v-if="flowRows[flowLongest]" class="mt-3 text-xs text-gray-500">가장 오래 걸리는 공정 · <b class="text-gray-800">{{ flowRows[flowLongest].name }}</b> {{ show(flowRows[flowLongest].days) }}{{ def.unit }} ( {{ flowRows[flowLongest].pct }}% )</p>
                </div>
            </div>
            <!-- 구성 -->
            <div v-else class="kd-card col-span-5 h-[240px] flex flex-col">
                <p class="kd-title truncate">{{ donutDef.title }} <span class="font-normal text-gray-400">· {{ periodLabel }}</span></p>
                <div class="flex-1 min-h-0 flex items-center gap-4 mt-1">
                    <div class="relative h-36 w-36 shrink-0">
                        <Doughnut :data="donutData" :options="donutOptions" />
                        <div class="absolute inset-0 flex flex-col items-center justify-center pointer-events-none">
                            <span class="text-[11px] text-gray-400">합계</span>
                            <span class="text-base font-bold tabular-nums">{{ donutCenter }}</span>
                        </div>
                    </div>
                    <ul class="flex-1 min-w-0 space-y-1.5 text-xs">
                        <li v-for="s in donutSlices" :key="s.name" class="flex items-center gap-2">
                            <i class="kd-dot shrink-0" :style="{ background: s.color }"></i>
                            <span class="flex-1 truncate text-gray-600" :title="s.name">{{ s.name }}</span>
                            <span class="w-11 text-right tabular-nums font-semibold">{{ s.pct }}%</span>
                        </li>
                    </ul>
                </div>
            </div>
        </div>

        <!-- 3줄 : 나눠 보기 -->
        <div class="kd-card shrink-0 h-[330px] flex flex-col">
            <div class="flex items-center gap-1">
                <button v-for="d in def.dims" :key="d.key" type="button" class="px-3 py-1.5 rounded-lg text-sm cursor-pointer"
                    :class="dim === d.key ? 'bg-blue-50 text-blue-700 font-semibold' : 'text-gray-500 hover:bg-gray-50'" @click="dim = d.key">{{ d.label }}</button>
                <span class="flex-1"></span>
                <template v-if="splitMode === 'pareto'">
                    <span class="kd-key"><i class="kd-dot" :style="{ background: C.blue }"></i>누적 80% 안</span>
                    <span class="kd-key"><i class="kd-dot" :style="{ background: C.teal }"></i>나머지</span>
                    <span class="kd-key"><i class="inline-block w-4 border-t-2" :style="{ borderColor: COLORS.gray600 }"></i>누적 %</span>
                    <span class="ml-2 text-[11px] text-gray-500">상위 {{ paretoTop.n }}개 유형이 불량의 <b>{{ paretoTop.pct }}%</b></span>
                </template>
                <template v-else-if="!isCount">
                    <span class="kd-key"><i class="kd-dot" :style="{ background: C.blue }"></i>목표 미달</span>
                    <span class="kd-key"><i class="kd-dot" :style="{ background: C.teal }"></i>목표 달성</span>
                    <span class="kd-key"><i class="kd-dash"></i>목표</span>
                    <span v-if="view.maxDots" class="kd-key"><i class="kd-dot border-2 bg-white" :style="{ borderColor: C.orange }"></i>가장 긴</span>
                </template>
                <span v-if="moreN && splitMode === 'bar'" class="ml-2 text-[11px] text-gray-400">나쁜 순 {{ BAR_MAX }}개 · 외 {{ moreN }}개는 표에</span>
            </div>
            <div class="flex-1 min-h-0 grid grid-cols-12 gap-4 mt-3">
                <div v-if="splitMode === 'pareto'" class="col-span-7 min-h-0"><Bar :data="paretoData" :options="paretoOptions" /></div>
                <!-- 가로 진행 막대 ( 비율 KPI — 0 ~ 100% · 목표 눈금 ) -->
                <div v-else-if="splitMode === 'progress'" class="col-span-7 min-h-0 overflow-auto pr-1 space-y-2.5">
                    <div v-for="r in worstFirst" :key="r.name" class="grid grid-cols-[8rem_1fr_4.5rem] items-center gap-3 text-xs">
                        <span class="truncate text-gray-600" :title="r.name">{{ r.name }}</span>
                        <div class="relative h-3 rounded-full bg-gray-100">
                            <i class="absolute inset-y-0 left-0 rounded-full" :style="{ width: `${Math.min(100, r.value / progMax * 100)}%`, background: meets(r.value) ? C.teal : C.blue }"></i>
                            <i class="absolute -top-1 -bottom-1 w-0.5 rounded bg-gray-500" :style="{ left: `${def.target / progMax * 100}%` }" :title="`목표 ${show(def.target)}${def.unit}`"></i>
                        </div>
                        <span class="text-right tabular-nums font-semibold">{{ show(r.value) }}<span class="ml-0.5 font-normal text-gray-400">{{ def.unit }}</span></span>
                    </div>
                </div>
                <div v-else class="col-span-7 min-h-0"><Bar :data="barData" :options="barOptions" /></div>
                <div class="col-span-5 min-h-0 overflow-auto">
                    <table class="w-full table-fixed text-xs">
                        <thead class="text-gray-400 sticky top-0 bg-white z-[1]">
                            <tr>
                                <th class="px-2 py-1.5 text-left font-medium">{{ dimName }}</th>
                                <th v-for="c in extraCols" :key="c.key" class="px-2 py-1.5 text-right font-medium w-20">{{ c.label }}</th>
                                <th class="px-2 py-1.5 text-right font-medium w-16">값</th>
                                <th v-if="!isCount" class="px-2 py-1.5 text-center font-medium w-14">목표</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in worstFirst" :key="r.name" class="border-t border-gray-100">
                                <td class="px-2 py-1.5 truncate" :title="r.name">{{ r.name }}</td>
                                <td v-for="c in extraCols" :key="c.key" class="px-2 py-1.5 text-right tabular-nums text-gray-500">{{ fmt(r.cell[c.key]) }}</td>
                                <td class="px-2 py-1.5 text-right tabular-nums font-semibold">{{ show(r.value) }}</td>
                                <td v-if="!isCount" class="px-2 py-1.5">
                                    <span class="flex items-center justify-center gap-0.5" :class="meets(r.value) ? 'text-green-700' : 'text-red-600'">
                                        <component :is="meets(r.value) ? CheckCircleIcon : ExclamationTriangleIcon" class="w-3.5 h-3.5" />{{ meets(r.value) ? '달성' : '미달' }}
                                    </span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive, computed, watch } from 'vue';
import { Line, Bar, Doughnut } from 'vue-chartjs';
import { Chart as ChartJS, Filler, LineController, BarController, Tooltip, Legend, BarElement, LineElement, PointElement, ArcElement, CategoryScale, LinearScale } from 'chart.js';
import { InformationCircleIcon, CheckCircleIcon, ExclamationTriangleIcon, ArrowUpIcon, ArrowDownIcon, MinusIcon, ShieldCheckIcon } from '@heroicons/vue/24/outline';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import { fmtNum } from '@core/Utils/format';
import { COLORS, CHART } from '@core/Utils/colors';
import { KPI_DEFS, DONUTS, mockKpi, valueOf, monthOptions, yearOptions, periodName, prevBase, quietDays } from '@core/Components/Kpi/kpiMock';

// 면적( Filler ) · 막대 위 목표 점선( Line + Bar 섞기 )
ChartJS.register(Filler, LineController, BarController, Tooltip, Legend, BarElement, LineElement, PointElement, ArcElement, CategoryScale, LinearScale);

const props = defineProps({
    kpi: { type: String, required: true },
});

// 색 — 범주 색은 CHART( 검사한 팔레트 ) · 청록 = 목표 달성 막대 · 게이지 구간은 상태색( 글자 이름과 같이 )
const C = { blue: CHART.blue, teal: '#3fb8a6', violet: CHART.violet, orange: CHART.orange, green: CHART.green, track: '#e8eef8' };
const ZONE = { bad: '#e5636b', warn: '#f0b44a', good: '#1baf7a' };
const BAR_MAX = 10;

// KPI 마다 바꿔 끼우는 칸 ( 12-22 ) — 없으면 기본( 시간당생산량 모양 )
//   trend : line 곡선 / bar 막대 · top : achieve 달성률 / budget 목표 대비 여유 · mid : gauge / safe 무사고 일수
//   compo : donut / flow 공정 소요 띠 · split : bar / progress 가로 진행 막대 / pareto( 불량 유형별일 때만 ) · subs : 보조 숫자 · maxDots : 막대에 가장 긴 값 점
const VIEWS = {
    uph:      {},
    equip:    { split: 'progress' },
    defect:   { split: 'pareto' },
    leadtime: { compo: 'flow', maxDots: true },
    ontime:   { split: 'progress', subs: 'ontime' },
    risk:     { trend: 'bar', top: 'budget', mid: 'safe', subs: 'risk' },
};

const UNITS  = [{ value: 'DAY', label: '일별' }, { value: 'WEEK', label: '주별' }, { value: 'MONTH', label: '월별' }];   // 그래프 점 하나의 간격 — 카드 기간도 따라 바뀐다( 아래 period )
const months = monthOptions();
const years  = yearOptions();
const def    = computed(() => ({ ...KPI_DEFS[props.kpi], key: props.kpi }));
const view   = computed(() => ({ trend: 'line', top: 'achieve', mid: 'gauge', compo: 'donut', split: 'bar', ...(VIEWS[props.kpi] ?? {}) }));
const month  = ref(months[0].value);
const year   = ref(years[0].value);
const unit   = ref('DAY');
// 기간 ( 12-22 ) : 일별 · 주별 = 달 · 월별 = 해 — 월별로 가면 고른 달의 해 · 돌아오면 그 해의 달( 올해면 이번 달 · 아니면 12월 )
const base   = computed(() => unit.value === 'MONTH' ? year.value : month.value);
watch(unit, (u, old) => {
    if (u === 'MONTH') year.value = month.value.slice(0, 4);
    else if (old === 'MONTH' && month.value.slice(0, 4) !== year.value) month.value = year.value === years[0].value ? months[0].value : `${year.value}-12`;
});
const dim    = ref(def.value.dims[0].key);
watch(() => props.kpi, () => { dim.value = def.value.dims[0].key; });

const data = computed(() => mockKpi(props.kpi, base.value, unit.value, dim.value));

// ---- 숫자 ----
const show  = (v) => (v === null || v === undefined) ? '—' : Number(v).toLocaleString('ko-KR', { minimumFractionDigits: def.value.kind === 'count' ? 0 : def.value.decimals, maximumFractionDigits: def.value.decimals });
const fmt   = (v) => (v === null || v === undefined) ? '' : fmtNum(v);
const meets = (v) => v !== null && (def.value.better === 'low' ? v <= def.value.target : v >= def.value.target);

const isCount  = computed(() => def.value.kind === 'count');
// 건수 KPI : 목표가 한 달 기준 — 월별( 한 해 )이면 지난 달 수로 나눠 월 평균 · 일별 · 주별은 한 달 그대로
const perMonth = (total, n) => isCount.value && unit.value === 'MONTH' ? (n ? Math.round(total.value / n * 10) / 10 : null) : valueOf(def.value, total);
const doneN    = computed(() => data.value.trend.filter(t => !t.future).length);
const current  = computed(() => perMonth(data.value.total, doneN.value));
const previous = computed(() => data.value.prevTotal ? perMonth(data.value.prevTotal, data.value.prevN) : null);
const diffPct  = computed(() => (current.value === null || !previous.value) ? null : Math.round((current.value - previous.value) / previous.value * 1000) / 10);
const diffGood = computed(() => diffPct.value !== null && diffPct.value !== 0 && (def.value.better === 'low' ? diffPct.value < 0 : diffPct.value > 0));
// 달성률 : 높을수록 좋음 = 현재 ÷ 목표 · 낮을수록 좋음 = 목표 ÷ 현재
const achieve  = computed(() => {
    const c = current.value, t = def.value.target;
    if (c === null || !t) return null;
    return def.value.better === 'low' ? (c ? t / c * 100 : 100) : c / t * 100;
});

const unitLabel   = computed(() => UNITS.find(u => u.value === unit.value).label);
const avgTail     = computed(() => isCount.value && unit.value === 'MONTH' ? ' · 월 평균' : '');
// 실제 기간 이름 ( 12-22 — 전에는 고른 달과 상관없이 「이번 달 · 지난달」 ) · 앞 기간 = kpiMock.prevBase 와 같은 칸
const period      = computed(() => periodName(base.value, unit.value));
const prevPeriod  = computed(() => periodName(prevBase(base.value, unit.value), unit.value));
const periodLabel = computed(() => period.value.title + avgTail.value);
const prevLabel   = computed(() => prevPeriod.value.title);
const dimName     = computed(() => (def.value.dims.find(d => d.key === dim.value)?.label ?? '').replace('별', '').replace(' 소요', ''));

// 보조 숫자 둘 : 비율 = 분자 · 분모 합 / 평균 = 완료 지시 · 가장 긴 / 건수 = 합계
const subStats = computed(() => {
    const d = def.value, t = data.value.total;
    if (view.value.subs === 'ontime') return [{ label: d.cols.num, value: fmt(t.num), unit: d.numUnit, accent: true }, { label: d.cols.late, value: fmt(t.late), unit: d.numUnit, danger: t.late > 0 }];
    if (view.value.subs === 'risk') {
        const hit = data.value.trend.filter(x => (x.value ?? 0) > 0).length;
        return [{ label: '기간 합계', value: fmt(t.value), unit: d.unit, accent: true }, { label: `발생한 ${({ DAY: '날', WEEK: '주', MONTH: '달' })[unit.value]}`, value: fmt(hit), unit: ({ DAY: '일', WEEK: '주', MONTH: '달' })[unit.value] }];
    }
    if (d.kind === 'ratio') return [
        { label: d.cols.num, value: fmt(t.num), unit: d.numUnit, accent: true },
        { label: d.cols.den, value: fmt(t.den), unit: d.denUnit },
    ];
    if (d.kind === 'avg') return [{ label: d.cols.den, value: fmt(t.den), unit: '건', accent: true }, { label: d.cols.max, value: fmt(t.max), unit: d.unit }];
    return [{ label: '기간 합계', value: fmt(t.value), unit: d.unit, accent: true }, { label: '칸 수', value: fmt(doneN.value), unit: '칸' }];
});

// ---- 순위 ----
const ranks      = computed(() => [...data.value.rows].sort((a, b) => def.value.better === 'low' ? a.value - b.value : b.value - a.value));   // 좋은 순
const worstFirst = computed(() => [...ranks.value].reverse());
const extraCols  = computed(() => {
    const c = def.value.cols;
    return [['num', c.num], ['den', c.den], ['late', c.late], ['max', c.max]].filter(([, label]) => label).map(([key, label]) => ({ key, label: label.replace(/\s*\(.*\)/, '') }));
});

// ---- 공통 그래프 ----
const axis = { grid: { color: '#eef2f7' }, border: { display: false }, ticks: { color: COLORS.gray400, font: { size: 11 } } };
const showTarget = computed(() => !isCount.value || unit.value === 'MONTH');
const fadeFill = (rgb, a0 = 0.28) => (ctx) => {
    const { ctx: c, chartArea } = ctx.chart;
    if (!chartArea) return `rgba(${rgb},0.1)`;
    const g = c.createLinearGradient(0, chartArea.top, 0, chartArea.bottom);
    g.addColorStop(0, `rgba(${rgb},${a0})`);
    g.addColorStop(1, `rgba(${rgb},0)`);
    return g;
};

// ---- 추이 ( 곡선 + 면적 · 흰 카드 ) ----
const tipState = reactive({ show: false, left: 0, top: 0, title: '', rows: [] });
function externalTip({ chart, tooltip }) {
    if (!tooltip || tooltip.opacity === 0 || !tooltip.dataPoints?.length) { tipState.show = false; return; }
    const i = tooltip.dataPoints[0].dataIndex, t = data.value.trend[i];
    tipState.title = t ? `${t.label}${t.range ? ` · ${t.range}` : ''}` : '';
    tipState.rows = t?.value === null
        ? [{ label: '실적', value: '아직 오지 않음', color: C.blue }]
        : [{ label: '실적', value: `${show(t.value)}`, color: C.blue }, ...(showTarget.value ? [{ label: '목표', value: show(def.value.target), color: COLORS.gray400 }] : [])];
    const W = 156, x = tooltip.caretX;
    tipState.left = x + 14 + W > chart.width ? x - 14 - W : x + 14;
    tipState.top  = Math.max(0, Math.min(chart.height - 120, tooltip.caretY - 60));
    tipState.show = true;
}
// 마우스 자리 세로 점선
const hoverLine = {
    id: 'kdHoverLine',
    afterDatasetsDraw(chart) {
        const a = chart.tooltip?.getActiveElements?.() ?? [];
        if (!a.length) return;
        const { ctx, chartArea } = chart, x = a[0].element.x;
        ctx.save();
        ctx.setLineDash([4, 4]); ctx.strokeStyle = '#c3cfdf'; ctx.lineWidth = 1;
        ctx.beginPath(); ctx.moveTo(x, chartArea.top); ctx.lineTo(x, chartArea.bottom); ctx.stroke();
        ctx.restore();
    },
};
const trendData = computed(() => ({
    labels: data.value.trend.map(t => t.label),
    datasets: [
        { label: '실적', data: data.value.trend.map(t => t.value), borderColor: C.blue, borderWidth: 2.5, tension: 0.4, fill: 'origin', backgroundColor: fadeFill('42,120,214'),
          pointRadius: 0, pointHoverRadius: 5, pointHoverBackgroundColor: '#fff', pointHoverBorderColor: C.blue, pointHoverBorderWidth: 2 },
        ...(showTarget.value ? [{ label: '목표', data: data.value.trend.map(() => def.value.target), borderColor: COLORS.gray400, borderWidth: 1.5, borderDash: [6, 5], pointRadius: 0, pointHitRadius: 0, fill: false }] : []),
    ],
}));
// 막대 추이 ( 위험작업 — 띄엄띄엄 생기는 건수 ) · 목표 점선은 월별만( 목표가 한 달 기준 )
const trendBarData = computed(() => ({
    labels: data.value.trend.map(t => t.label),
    datasets: [
        { type: 'bar', label: '실적', data: data.value.trend.map(t => t.value), backgroundColor: C.blue, borderRadius: { topLeft: 5, topRight: 5 }, borderSkipped: 'start', maxBarThickness: 26, order: 2 },
        ...(showTarget.value ? [{ type: 'line', label: '목표', data: data.value.trend.map(() => def.value.target), borderColor: COLORS.gray400, borderWidth: 1.5, borderDash: [6, 5], pointRadius: 0, pointHitRadius: 0, fill: false, order: 1 }] : []),
    ],
}));
const trendOptions = computed(() => ({
    responsive: true, maintainAspectRatio: false, animation: false,
    interaction: { mode: 'index', intersect: false },
    plugins: { legend: { display: false }, tooltip: { enabled: false, external: externalTip } },
    scales: {
        x: { ...axis, grid: { display: false }, ticks: { ...axis.ticks, maxRotation: 0, autoSkipPadding: 12 } },
        y: { ...axis, beginAtZero: true },
    },
}));

// ---- 스파크라인 ----
const sparkData = computed(() => ({
    labels: data.value.trend.map(t => t.label),
    datasets: [{ data: data.value.trend.map(t => t.value), borderColor: COLORS.gray400, borderWidth: 1.5, tension: 0.4, pointRadius: 0, fill: 'origin', backgroundColor: fadeFill('148,163,184', 0.25) }],
}));
const sparkOptions = { responsive: true, maintainAspectRatio: false, animation: false, plugins: { legend: { display: false }, tooltip: { enabled: false } },
    scales: { x: { display: false }, y: { display: false, beginAtZero: true } }, events: [] };

// ---- 게이지 ( 미달 · 주의 · 달성 · 바늘 ) ----
//   주의 = 목표의 90 ~ 100% ( 낮을수록 좋음이면 100 ~ 110% ) · 끝 = 목표 × 1.3 또는 지금 값 × 1.1 중 큰 쪽
const gaugeMax = computed(() => {
    const t = def.value.target;
    return Math.max(t * 1.3, (current.value ?? 0) * 1.1, def.value.pct && def.value.better === 'high' ? Math.min(100, t * 1.3) : 0);
});
const gaugeZones = computed(() => {
    const t = def.value.target, m = gaugeMax.value, s = (v) => show(Math.round(v * 10) / 10);
    return def.value.better === 'low'
        ? [{ label: '달성', from: 0, to: t, color: ZONE.good, range: `~${s(t)}` }, { label: '주의', from: t, to: t * 1.1, color: ZONE.warn, range: `~${s(t * 1.1)}` }, { label: '미달', from: t * 1.1, to: m, color: ZONE.bad, range: `${s(t * 1.1)}~` }]
        : [{ label: '미달', from: 0, to: t * 0.9, color: ZONE.bad, range: `~${s(t * 0.9)}` }, { label: '주의', from: t * 0.9, to: t, color: ZONE.warn, range: `~${s(t)}` }, { label: '달성', from: t, to: m, color: ZONE.good, range: `${s(t)}~` }];
});
const gaugeData = computed(() => ({
    labels: gaugeZones.value.map(z => z.label),
    datasets: [{ data: gaugeZones.value.map(z => Math.max(0, z.to - z.from)), backgroundColor: gaugeZones.value.map(z => z.color), borderWidth: 0, spacing: 2 }],
}));
const gaugeOptions = { responsive: true, maintainAspectRatio: false, animation: false, rotation: -90, circumference: 180, cutout: '74%',
    layout: { padding: { top: 4, bottom: 4 } }, plugins: { legend: { display: false }, tooltip: { enabled: false } }, events: [] };
const needle = {
    id: 'kdNeedle',
    afterDatasetsDraw(chart) {
        const arc = chart.getDatasetMeta(0)?.data?.[0];
        if (!arc || current.value === null) return;
        const f = Math.max(0, Math.min(1, current.value / gaugeMax.value));
        const a = Math.PI + f * Math.PI, { x, y, innerRadius: r } = arc, ctx = chart.ctx;
        const p = (rad, off = 0) => [x + Math.cos(a + off) * rad, y + Math.sin(a + off) * rad];
        ctx.save();
        ctx.fillStyle = '#334155';
        ctx.beginPath();
        ctx.moveTo(...p(r - 3)); ctx.lineTo(...p(r - 17, 0.07)); ctx.lineTo(...p(r - 17, -0.07));
        ctx.closePath(); ctx.fill();
        ctx.restore();
    },
};

// ---- 구성 도넛 ----
const SLICE = [C.blue, C.teal, C.violet, C.orange];
const donutDef  = computed(() => DONUTS[props.kpi]);
const donutRows = computed(() => donutDef.value.dim && donutDef.value.dim !== dim.value ? mockKpi(props.kpi, base.value, unit.value, donutDef.value.dim).rows : data.value.rows);
const donutSlices = computed(() => {
    const d = donutDef.value;
    let parts;
    if (d.mode === 'split') {
        const t = data.value.total;
        parts = [{ name: d.names[0], value: t.num, color: C.blue }, { name: d.names[1], value: Math.max(0, Math.round((t.den - t.num) * 10) / 10), color: '#cfd8e6' }];
    } else {
        const rows = donutRows.value;
        parts = rows.slice(0, 4).map((r, i) => ({ name: r.name, value: Number(r.cell[d.field] ?? r.value) || 0, color: SLICE[i] }));
        if (rows.length > 4) parts.push({ name: '기타', value: rows.slice(4).reduce((s, r) => s + (Number(r.cell[d.field] ?? r.value) || 0), 0), color: '#cfd8e6' });
    }
    const sum = parts.reduce((s, p) => s + p.value, 0);
    const k = d.scaleTo === 'current' && sum ? (current.value ?? 0) / sum : 1;
    return parts.map(p => ({ ...p, value: Math.round(p.value * k * 10) / 10, pct: sum ? (p.value / sum * 100).toFixed(1) : '0.0' }));
});
const donutCenter = computed(() => `${fmt(Math.round(donutSlices.value.reduce((s, p) => s + p.value, 0) * 10) / 10)}${donutDef.value.unit}`);
const donutData = computed(() => ({
    labels: donutSlices.value.map(s => s.name),
    datasets: [{ data: donutSlices.value.map(s => s.value), backgroundColor: donutSlices.value.map(s => s.color), borderColor: '#fff', borderWidth: 3, borderRadius: 4, hoverOffset: 4 }],
}));
const donutOptions = computed(() => ({
    responsive: true, maintainAspectRatio: false, animation: false, cutout: '72%',
    plugins: { legend: { display: false }, tooltip: { callbacks: { label: (c) => ` ${c.label} ${fmt(c.raw)} ${donutDef.value.unit} · ${donutSlices.value[c.dataIndex]?.pct}%` } } },
}));

// ---- 나눠 보기 막대 ( 나쁜 순 10개까지 · 미달 = 파랑 ) ----
const barRows = computed(() => worstFirst.value.slice(0, BAR_MAX));
const moreN   = computed(() => Math.max(0, worstFirst.value.length - BAR_MAX));
const barData = computed(() => ({
    labels: barRows.value.map(r => r.name),
    datasets: [
        { type: 'bar', label: def.value.title, data: barRows.value.map(r => r.value), backgroundColor: barRows.value.map(r => isCount.value || meets(r.value) ? (isCount.value ? C.blue : C.teal) : C.blue),
          borderRadius: { topLeft: 6, topRight: 6 }, borderSkipped: 'start', maxBarThickness: 34, order: 2 },
        ...(isCount.value ? [] : [{ type: 'line', label: '목표', data: barRows.value.map(() => def.value.target), borderColor: COLORS.gray400, borderWidth: 1.5, borderDash: [6, 5], pointRadius: 0, pointHitRadius: 0, fill: false, order: 1 }]),
        ...(view.value.maxDots ? [{ type: 'line', label: '가장 긴', data: barRows.value.map(r => r.cell.max ?? null), showLine: false, pointRadius: 5, pointHoverRadius: 6, pointBackgroundColor: '#fff', pointBorderColor: C.orange, pointBorderWidth: 2, order: 0 }] : []),
    ],
}));
const barOptions = computed(() => ({
    responsive: true, maintainAspectRatio: false, animation: false,
    plugins: { legend: { display: false }, tooltip: { callbacks: { label: (c) => c.dataset.type === 'line' ? ` ${c.dataset.label} ${show(c.raw)} ${def.value.unit}` : ` ${show(c.raw)} ${def.value.unit}${isCount.value ? '' : ` · ${meets(c.raw) ? '달성' : '미달'}`}` } } },
    scales: {
        x: { ...axis, grid: { display: false }, ticks: { ...axis.ticks, color: COLORS.gray600, maxRotation: 0, autoSkip: false, callback: shortTick } },
        y: { ...axis, beginAtZero: true },
    },
}));
function shortTick(v) { const s = this.getLabelForValue(v); return s.length > 8 ? `${s.slice(0, 7)}…` : s; }

// ---- 가로 진행 막대 ( 설비가동률 · 납기준수율 ) — % 면 0 ~ 100 · 아니면 가장 큰 값 기준 ----
const progMax = computed(() => def.value.pct ? 100 : Math.max(def.value.target, ...data.value.rows.map(r => r.value ?? 0)) * 1.1);

// ---- 파레토 ( 공정불량률 · 불량 유형별 ) — 막대 = 그 유형의 불량 비중 % · 선 = 누적 % · 축 하나( 0 ~ 100% ) ----
//   누적 80% 안에 드는 유형( 먼저 잡을 것 )은 파랑 · 나머지 청록
const splitMode = computed(() => view.value.split === 'pareto' ? (dim.value === 'dtype' ? 'pareto' : 'bar') : view.value.split);
const pareto = computed(() => {
    const rows = [...data.value.rows].sort((a, b) => (b.cell.num ?? 0) - (a.cell.num ?? 0));
    const sum  = rows.reduce((s, r) => s + (r.cell.num ?? 0), 0) || 1;
    let acc = 0;
    return rows.map(r => { const share = (r.cell.num ?? 0) / sum * 100; const before = acc; acc += share; return { name: r.name, num: r.cell.num, share: Math.round(share * 10) / 10, cum: Math.round(acc * 10) / 10, vital: before < 80 }; });
});
const paretoTop = computed(() => { const v = pareto.value.filter(p => p.vital); return { n: v.length, pct: v.length ? v[v.length - 1].cum : 0 }; });
const paretoData = computed(() => ({
    labels: pareto.value.map(p => p.name),
    datasets: [
        { type: 'bar', label: '비중', data: pareto.value.map(p => p.share), backgroundColor: pareto.value.map(p => p.vital ? C.blue : C.teal), borderRadius: { topLeft: 6, topRight: 6 }, borderSkipped: 'start', maxBarThickness: 40, order: 2 },
        { type: 'line', label: '누적', data: pareto.value.map(p => p.cum), borderColor: COLORS.gray600, borderWidth: 2, pointRadius: 3, pointBackgroundColor: COLORS.gray600, tension: 0, fill: false, order: 1 },
    ],
}));
const paretoOptions = computed(() => ({
    responsive: true, maintainAspectRatio: false, animation: false,
    interaction: { mode: 'index', intersect: false },
    plugins: { legend: { display: false }, tooltip: { callbacks: { label: (c) => c.dataset.label === '누적' ? ` 누적 ${c.raw}%` : ` 비중 ${c.raw}% · ${fmt(pareto.value[c.dataIndex]?.num)} EA` } } },
    scales: {
        x: { ...axis, grid: { display: false }, ticks: { ...axis.ticks, color: COLORS.gray600, maxRotation: 0, autoSkip: false, callback: shortTick } },
        y: { ...axis, min: 0, max: 100, ticks: { ...axis.ticks, callback: (v) => `${v}%` } },
    },
}));

// ---- 공정별 소요 띠 ( 제조리드타임 ) — 공정별 평균의 비중 × 이번 기간 리드타임 ( 합 = 카드 값 ) · 공정 순서대로 ----
const flowRows = computed(() => {
    const rows = dim.value === 'process' ? data.value.rows : mockKpi(props.kpi, base.value, unit.value, 'process').rows;
    const sum  = rows.reduce((s, r) => s + (r.value ?? 0), 0);
    if (!sum || current.value === null) return [];
    return rows.map(r => ({ name: r.name, days: Math.round((r.value ?? 0) / sum * current.value * 10) / 10, pct: Math.round((r.value ?? 0) / sum * 1000) / 10 }));
});
const flowLongest = computed(() => flowRows.value.reduce((best, f, i, a) => f.days > (a[best]?.days ?? -1) ? i : best, 0));

// ---- 위험작업 : 목표 대비 여유 · 무사고 일수 ----
const budgetLeft = computed(() => current.value === null ? null : Math.round((def.value.target - current.value) * 10) / 10);
const budgetPct  = computed(() => current.value === null || !def.value.target ? 0 : Math.min(100, current.value / def.value.target * 100));
const quiet      = computed(() => view.value.mid === 'safe' ? quietDays(props.kpi) : { days: 0, last: null });
</script>

<style scoped>
.kd { background: #f2f5fa; }
.kd-filter { background: rgba(242, 245, 250, 0.96); backdrop-filter: blur(4px); }
.kd-card { background: #fff; border-radius: 18px; padding: 18px 20px; box-shadow: 0 6px 24px rgba(30, 64, 120, 0.06); min-width: 0; }
.kd-title { font-size: 13px; font-weight: 600; color: #475569; }
.kd-key { display: inline-flex; align-items: center; gap: 5px; font-size: 11px; color: #64748b; white-space: nowrap; }
.kd-dot { display: inline-block; width: 8px; height: 8px; border-radius: 99px; }
.kd-dash { display: inline-block; width: 16px; border-top: 2px dashed #94a3b8; }
.kd-tip { position: absolute; width: 156px; padding: 10px 14px; background: #fff; border-radius: 14px; box-shadow: 0 8px 28px rgba(30, 64, 120, 0.16); pointer-events: none; z-index: 5; }
</style>
