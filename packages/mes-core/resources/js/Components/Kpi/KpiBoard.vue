<!-- KPI 공통 판 ( 12-22 · KPI 10001 ~ 10006 샘플 ) — 지금은 예시 데이터( kpiMock ) · 화면 모양을 정하려는 것
     - 맨 위 : 「예시 데이터」 안내 · 계산식 · 데이터 출처
     - 거르기 한 줄 : 기간( 달 ) · 단위( 일 · 주 · 월 ) — 고르면 바로 다시 그린다
     - 카드 넷 : 이번 기간 · 목표 · 지난 기간( 차이 ) · 가장 나쁜 항목 — 목표 달성 / 미달은 아이콘 + 글자로( 색만으로 알리지 않는다 )
     - 추이 : 막대 = 실적 · 점선 = 목표 ( 축 하나 ) · 오른쪽 도넛 = 구성( 가동 / 비가동 · 유형별 비중 … — kpiMock.DONUTS · 가운데 = 합계 · 옆 목록 = 값 · % )
     - 나눠 보기 : 탭( 공정별 · 품목별 … ) · 왼쪽 막대( 나쁜 순 ) · 오른쪽 표( 분자 · 분모 · 값 · 목표 대비 )
     - 데이터를 연결하면 mockKpi 대신 서버가 같은 모양을 돌려준다 -->
<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">
        <!-- 예시 안내 -->
        <div class="flex items-start gap-2 px-3 py-2 mb-2 rounded border border-amber-200 bg-amber-50 text-xs text-amber-900 shrink-0">
            <InformationCircleIcon class="w-4 h-4 mt-px shrink-0" />
            <p><b>예시 데이터</b>로 그린 샘플 화면입니다 ( 숫자 · 이름은 모두 가상 ). · <b>계산</b> : {{ def.formula }} · <b>데이터</b> : {{ def.source }}</p>
        </div>

        <!-- 거르기 -->
        <div class="flex flex-wrap items-center gap-2 px-3 py-2 mb-3 border border-gray-200 bg-gray-50/70 shrink-0">
            <span class="text-xs text-gray-500">기간</span>
            <BaseSelect v-model="month" :options="months" class="w-36" />
            <span class="ml-2 text-xs text-gray-500">단위</span>
            <div class="inline-flex rounded border border-gray-300 overflow-hidden">
                <button v-for="u in UNITS" :key="u.value" type="button" class="px-3 h-8 text-sm cursor-pointer border-l first:border-l-0 border-gray-300"
                    :class="unit === u.value ? 'bg-blue-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50'" @click="unit = u.value">{{ u.label }}</button>
            </div>
            <span class="ml-auto text-[11px] text-gray-400">{{ periodNote }}</span>
        </div>

        <!-- 카드 -->
        <div class="grid grid-cols-4 gap-3 mb-3 shrink-0">
            <div class="min-w-0 min-h-[84px] px-4 py-3 rounded border border-gray-200 bg-white leading-snug">
                <p class="text-xs text-gray-500">{{ periodLabel }}</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums">{{ show(current) }}<span class="ml-1 text-sm font-normal text-gray-500">{{ def.unit }}</span></p>
                <p v-if="current !== null" class="mt-0.5 flex items-start gap-1 text-xs" :class="meets(current) ? 'text-green-700' : 'text-red-600'">
                    <component :is="meets(current) ? CheckCircleIcon : ExclamationTriangleIcon" class="w-3.5 h-3.5 mt-px shrink-0" />{{ meets(current) ? '목표 달성' : '목표 미달' }}
                </p>
            </div>
            <div class="min-w-0 min-h-[84px] px-4 py-3 rounded border border-gray-200 bg-white leading-snug">
                <p class="text-xs text-gray-500">목표</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums">{{ show(def.target) }}<span class="ml-1 text-sm font-normal text-gray-500">{{ def.unit }} {{ def.better === 'low' ? '이하' : '이상' }}</span></p>
                <p class="mt-0.5 text-xs text-gray-400">샘플은 고정값 · 실제는 시스템 설정</p>
            </div>
            <div class="min-w-0 min-h-[84px] px-4 py-3 rounded border border-gray-200 bg-white leading-snug">
                <p class="text-xs text-gray-500">{{ prevLabel }}</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums">{{ show(previous) }}<span class="ml-1 text-sm font-normal text-gray-500">{{ def.unit }}</span></p>
                <p v-if="diff !== null" class="mt-0.5 flex items-start gap-1 text-xs" :class="diffGood ? 'text-green-700' : diff === 0 ? 'text-gray-500' : 'text-red-600'">
                    <component :is="diff > 0 ? ArrowUpIcon : diff < 0 ? ArrowDownIcon : MinusIcon" class="w-3.5 h-3.5 mt-px shrink-0" />
                    지금이 {{ show(Math.abs(diff)) }}{{ def.unit === '%' ? '%p' : ` ${def.unit}` }} {{ diff > 0 ? '높음' : diff < 0 ? '낮음' : '같음' }}{{ diff === 0 ? '' : diffGood ? ' · 좋아짐' : ' · 나빠짐' }}
                </p>
            </div>
            <div class="min-w-0 min-h-[84px] px-4 py-3 rounded border border-gray-200 bg-white leading-snug">
                <p class="text-xs text-gray-500">가장 {{ def.better === 'low' ? '높은' : '낮은' }} {{ dimLabel.replace('별', '').replace(' 소요', '') }}</p>
                <p class="mt-1 text-lg font-semibold truncate" :title="worst?.name">{{ worst?.name ?? '—' }}</p>
                <p v-if="worst" class="text-xs text-gray-500 tabular-nums">{{ show(worst.value) }} {{ def.unit }}</p>
            </div>
        </div>

        <!-- 추이 · 구성 -->
        <div class="grid grid-cols-3 gap-3 mb-3 shrink-0">
            <div class="col-span-2 h-64 px-3 py-2 rounded border border-gray-200 bg-white">
                <p class="text-xs font-semibold text-gray-600">{{ def.title }} 추이 <span class="font-normal text-gray-400">( {{ def.unit }} · {{ UNITS.find(u => u.value === unit).label }} 단위 )</span></p>
                <div class="h-[calc(100%-1.25rem)]"><BasicChart type="bar" :data="trendData" :options="trendOptions" /></div>
            </div>
            <div class="h-64 min-w-0 px-3 py-2 rounded border border-gray-200 bg-white flex flex-col">
                <p class="text-xs font-semibold text-gray-600 truncate">{{ donutDef.title }} <span class="font-normal text-gray-400">( {{ periodLabel }} )</span></p>
                <div class="flex-1 min-h-0 flex items-center gap-3">
                    <div class="relative h-40 w-40 shrink-0">
                        <BasicChart type="doughnut" :data="donutData" :options="donutOptions" />
                        <div class="absolute inset-0 flex flex-col items-center justify-center pointer-events-none">
                            <span class="text-[11px] text-gray-500">{{ donutDef.mode === 'split' ? def.title : '합계' }}</span>
                            <span class="text-lg font-semibold tabular-nums">{{ donutCenter }}</span>
                        </div>
                    </div>
                    <ul class="flex-1 min-w-0 space-y-1.5 text-xs">
                        <li v-for="s in donutSlices" :key="s.name" class="flex items-center gap-1.5">
                            <span class="w-2.5 h-2.5 rounded-sm shrink-0" :style="{ background: s.color }"></span>
                            <span class="flex-1 truncate text-gray-700" :title="s.name">{{ s.name }}</span>
                            <span class="tabular-nums text-gray-500">{{ fmt(s.value) }}</span>
                            <span class="w-11 text-right tabular-nums font-semibold">{{ s.pct }}%</span>
                        </li>
                    </ul>
                </div>
            </div>
        </div>

        <!-- 나눠 보기 -->
        <div class="flex-1 min-h-[260px] flex flex-col rounded border border-gray-200 bg-white overflow-hidden">
            <div class="flex items-center gap-1 px-2 border-b border-gray-200 bg-gray-50/70 shrink-0">
                <button v-for="d in def.dims" :key="d.key" type="button" class="px-3 py-2 text-sm cursor-pointer border-b-2 -mb-px"
                    :class="dim === d.key ? 'border-blue-600 text-blue-700 font-semibold' : 'border-transparent text-gray-500 hover:text-gray-700'" @click="dim = d.key">{{ d.label }}</button>
                <span class="ml-auto text-[11px] text-gray-400 pr-1">{{ def.better === 'low' ? '높은' : '낮은' }} 순 · 표는 그래프와 같은 숫자</span>
            </div>
            <div class="flex-1 min-h-0 grid grid-cols-2 gap-3 p-3">
                <div class="min-h-0"><BasicChart type="bar" :data="rankData" :options="rankOptions" /></div>
                <div class="min-h-0 overflow-auto border border-gray-200 rounded">
                    <table class="w-full table-fixed text-xs">
                        <thead class="bg-gray-50 text-gray-500 sticky top-0 z-[1]">
                            <tr>
                                <th class="px-2 py-1.5 text-left">{{ dimLabel.replace('별', '').replace(' 소요', '') }}</th>
                                <th v-for="c in extraCols" :key="c.key" class="px-2 py-1.5 text-right w-24">{{ c.label }}</th>
                                <th class="px-2 py-1.5 text-right w-24">{{ def.title }}</th>
                                <th v-if="!isCount" class="px-2 py-1.5 text-center w-24">목표 대비</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="r in ranked" :key="r.name" class="border-t">
                                <td class="px-2 py-1.5 truncate" :title="r.name">{{ r.name }}</td>
                                <td v-for="c in extraCols" :key="c.key" class="px-2 py-1.5 text-right tabular-nums text-gray-600">{{ fmt(r.cell[c.key]) }}</td>
                                <td class="px-2 py-1.5 text-right tabular-nums font-semibold">{{ show(r.value) }}</td>
                                <td v-if="!isCount" class="px-2 py-1.5">
                                    <span class="flex items-center justify-center gap-1" :class="meets(r.value) ? 'text-green-700' : 'text-red-600'">
                                        <component :is="meets(r.value) ? CheckCircleIcon : ExclamationTriangleIcon" class="w-3.5 h-3.5" />{{ meets(r.value) ? '달성' : '미달' }}
                                    </span>
                                </td>
                            </tr>
                            <tr class="border-t bg-gray-50 font-semibold">
                                <td class="px-2 py-1.5">전체 ( 기간 )</td>
                                <td v-for="c in extraCols" :key="c.key" class="px-2 py-1.5 text-right tabular-nums">{{ fmt(data.total[c.key]) }}</td>
                                <td class="px-2 py-1.5 text-right tabular-nums">{{ show(valueOf(def, data.total)) }}</td>
                                <td v-if="!isCount"></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, computed, watch } from 'vue';
import { Chart as ChartJS, BarController, LineController } from 'chart.js';
import { InformationCircleIcon, CheckCircleIcon, ExclamationTriangleIcon, ArrowUpIcon, ArrowDownIcon, MinusIcon } from '@heroicons/vue/24/outline';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import BasicChart from '@core/Components/Basic/BasicChart.vue';
import { fmtNum } from '@core/Utils/format';
import { COLORS, CHART } from '@core/Utils/colors';
import { KPI_DEFS, DONUTS, mockKpi, valueOf, monthOptions } from '@core/Components/Kpi/kpiMock';

// 막대 + 점선( 목표 )을 한 그래프에 — 섞어 그리려면 두 컨트롤러가 다 있어야 한다
ChartJS.register(BarController, LineController);

const props = defineProps({
    kpi: { type: String, required: true },   // KPI_DEFS 의 키 : risk · uph · equip · defect · leadtime · ontime
});

const UNITS  = [{ value: 'DAY', label: '일' }, { value: 'WEEK', label: '주' }, { value: 'MONTH', label: '월' }];
const months = monthOptions();
const def    = computed(() => ({ ...KPI_DEFS[props.kpi], key: props.kpi }));
const month  = ref(months[0].value);
const unit   = ref('DAY');
const dim    = ref(def.value.dims[0].key);
watch(() => props.kpi, () => { dim.value = def.value.dims[0].key; });

const data = computed(() => mockKpi(props.kpi, month.value, unit.value, dim.value));

// ---- 숫자 ----
const show = (v) => (v === null || v === undefined) ? '—' : Number(v).toLocaleString('ko-KR', { minimumFractionDigits: def.value.kind === 'count' ? 0 : def.value.decimals, maximumFractionDigits: def.value.decimals });
const fmt  = (v) => (v === null || v === undefined) ? '' : fmtNum(v);
const meets = (v) => v !== null && (def.value.better === 'low' ? v <= def.value.target : v >= def.value.target);

// 건수 KPI : 목표가 한 달 기준이라 주 · 월 단위면 월 평균으로 ( 12주 = 84일 ÷ 30.4 · 12개월 = 지난 달 수 )
const isCount  = computed(() => def.value.kind === 'count');
const monthsOf = (n) => unit.value === 'DAY' ? 1 : unit.value === 'WEEK' ? n * 7 / 30.4 : n;
const perMonth = (total, n) => isCount.value && unit.value !== 'DAY' ? (n ? Math.round(total.value / monthsOf(n) * 10) / 10 : null) : valueOf(def.value, total);
const doneN    = computed(() => data.value.trend.filter(t => !t.future).length);
const current  = computed(() => perMonth(data.value.total, doneN.value));
const previous = computed(() => data.value.prevTotal ? perMonth(data.value.prevTotal, 12) : null);
const diff     = computed(() => (current.value === null || previous.value === null) ? null : Math.round((current.value - previous.value) * 10 ** def.value.decimals) / 10 ** def.value.decimals);
const diffGood = computed(() => diff.value !== null && diff.value !== 0 && (def.value.better === 'low' ? diff.value < 0 : diff.value > 0));

const avgTail     = computed(() => isCount.value && unit.value !== 'DAY' ? ' · 월 평균' : '');
const periodLabel = computed(() => ({ DAY: '이번 달', WEEK: '최근 12주', MONTH: '최근 12개월' }[unit.value]) + avgTail.value);
const prevLabel   = computed(() => ({ DAY: '지난달', WEEK: '그 앞 12주', MONTH: '그 앞 12개월' }[unit.value]) + avgTail.value);
const periodNote  = computed(() => ({ DAY: '고른 달의 날짜별 · 일요일은 거의 없음', WEEK: '고른 달 끝에서 거꾸로 12주', MONTH: '고른 달까지 12개월' }[unit.value]));
const dimLabel    = computed(() => def.value.dims.find(d => d.key === dim.value)?.label ?? '');

// 나쁜 순 ( 낮을수록 좋음 = 높은 순 )
const ranked = computed(() => [...data.value.rows].sort((a, b) => def.value.better === 'low' ? b.value - a.value : a.value - b.value));
const worst  = computed(() => ranked.value[0] ?? null);

// 표의 앞 열 : 분자 · 분모 ( 비율 ) / 완료 지시 · 가장 긴 ( 평균 ) / 없음 ( 건수 )
const extraCols = computed(() => {
    const c = def.value.cols;
    return [['num', c.num], ['den', c.den], ['late', c.late], ['max', c.max]].filter(([, label]) => label).map(([key, label]) => ({ key, label }));
});

// ---- 그래프 ----
const axis = { grid: { color: COLORS.gray200 }, border: { display: false }, ticks: { color: COLORS.gray500, font: { size: 11 } } };
const tip  = (v) => `${show(v)} ${def.value.unit}`;

const showTarget = computed(() => !isCount.value || unit.value === 'MONTH');   // 건수 목표는 한 달 기준 — 일 · 주 칸에는 긋지 않는다
const trendData = computed(() => ({
    labels: data.value.trend.map(t => t.label),
    datasets: [
        { type: 'bar', label: '실적', data: data.value.trend.map(t => t.value), backgroundColor: CHART.blue, borderRadius: 4, borderSkipped: 'start', maxBarThickness: 28, order: 2 },
        { type: 'line', label: `목표 ( ${show(def.value.target)} ${def.value.unit} ${def.value.better === 'low' ? '이하' : '이상'} )`, data: data.value.trend.map(() => def.value.target),
          borderColor: COLORS.gray600, borderWidth: 2, borderDash: [6, 4], pointRadius: 0, pointHitRadius: 0, fill: false, order: 1 },
    ].filter(d => d.type === 'bar' || showTarget.value),
}));
const trendOptions = computed(() => ({
    responsive: true, maintainAspectRatio: false, animation: false,
    interaction: { mode: 'index', intersect: false },
    plugins: {
        legend: { position: 'top', align: 'end', labels: { boxWidth: 12, boxHeight: 12, color: COLORS.gray600, font: { size: 11 } } },
        tooltip: { callbacks: { label: (c) => c.dataset.type === 'line' ? ` 목표 ${tip(c.raw)}` : (c.raw === null ? ' 아직 오지 않은 기간' : ` 실적 ${tip(c.raw)}`) } },
    },
    scales: {
        x: { ...axis, grid: { display: false } },
        y: { ...axis, beginAtZero: true, ...(def.value.pct && def.value.better === 'high' ? { suggestedMax: 100 } : {}) },
    },
}));

// ---- 도넛 ( 구성 ) ----
//   색은 항목에 붙는다( 나눠 보기 이름 순서 · 순위가 아니다 ) — 앞 4개 = 범주 4색, 나머지는 「기타」 회색
const SLICE_COLORS = [CHART.blue, CHART.orange, CHART.green, CHART.violet];
const donutDef  = computed(() => DONUTS[props.kpi]);
const donutRows = computed(() => donutDef.value.dim && donutDef.value.dim !== dim.value
    ? mockKpi(props.kpi, month.value, unit.value, donutDef.value.dim).rows
    : data.value.rows);
const donutSlices = computed(() => {
    const d = donutDef.value;
    let parts;
    if (d.mode === 'split') {
        const t = data.value.total;
        parts = [{ name: d.names[0], value: t.num, color: CHART.blue }, { name: d.names[1], value: Math.max(0, Math.round((t.den - t.num) * 10) / 10), color: COLORS.gray300 }];
    } else {
        const rows = donutRows.value;
        parts = rows.slice(0, 4).map((r, i) => ({ name: r.name, value: Number(r.cell[d.field] ?? r.value) || 0, color: SLICE_COLORS[i] }));
        if (rows.length > 4) parts.push({ name: '기타', value: rows.slice(4).reduce((s, r) => s + (Number(r.cell[d.field] ?? r.value) || 0), 0), color: COLORS.gray400 });
    }
    const sum = parts.reduce((s, p) => s + p.value, 0);
    // scaleTo current : 비중만 쓰고 합을 이번 기간 값에 맞춘다 ( 공정별 평균을 그냥 더하면 리드타임보다 커진다 )
    const k = d.scaleTo === 'current' && sum ? (current.value ?? 0) / sum : 1;
    return parts.map(p => ({ ...p, value: Math.round(p.value * k * 10) / 10, pct: sum ? (p.value / sum * 100).toFixed(1) : '0.0' }));
});
const donutCenter = computed(() => donutDef.value.mode === 'split' || donutDef.value.scaleTo === 'current'
    ? `${show(donutDef.value.mode === 'split' ? valueOf(def.value, data.value.total) : current.value)}${def.value.unit}`
    : `${fmt(Math.round(donutSlices.value.reduce((s, p) => s + p.value, 0) * 10) / 10)}${donutDef.value.unit}`);
const donutData = computed(() => ({
    labels: donutSlices.value.map(s => s.name),
    datasets: [{ data: donutSlices.value.map(s => s.value), backgroundColor: donutSlices.value.map(s => s.color), borderColor: COLORS.white, borderWidth: 2, hoverOffset: 4 }],
}));
const donutOptions = computed(() => ({
    responsive: true, maintainAspectRatio: false, animation: false, cutout: '66%',
    plugins: {
        legend: { display: false },   // 옆 목록이 범례 ( 이름 · 값 · % )
        tooltip: { callbacks: { label: (c) => ` ${c.label} ${fmt(c.raw)} ${donutDef.value.unit} · ${donutSlices.value[c.dataIndex]?.pct}%` } },
    },
}));

// 나눠 보기 막대 ( 가로 · 한 계열 )
const rankData = computed(() => ({
    labels: ranked.value.map(r => r.name),
    datasets: [{ label: def.value.title, data: ranked.value.map(r => r.value), backgroundColor: CHART.blue, borderRadius: 4, borderSkipped: 'start', maxBarThickness: 22 }],
}));
const rankOptions = computed(() => ({
    responsive: true, maintainAspectRatio: false, animation: false, indexAxis: 'y',
    plugins: { legend: { display: false }, tooltip: { callbacks: { label: (c) => ` ${tip(c.raw)}` } } },
    scales: {
        x: { ...axis, beginAtZero: true },
        y: { ...axis, grid: { display: false }, ticks: { ...axis.ticks, color: COLORS.gray700 } },
    },
}));
</script>
