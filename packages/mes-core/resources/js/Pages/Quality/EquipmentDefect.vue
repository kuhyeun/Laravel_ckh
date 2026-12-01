<!-- 설비별 불량분석 ( 12-01 · 품질관리 6009 — 조회만 ) — 서버 Quality/EquipmentDefectController
     - 공정 불량( 외주 검사 · 취소 제외 )을 불량 설비로 묶는다 · 설비 = 실적에 붙은 불량은 그 실적 설비 · 공정검사에서 고른 설비 · 아니면 실적으로 추정
     - 위 : 불량 건수 · 불량 수량 · 생산 수량( 같은 기간 공정 실적 ) · 불량률
     - 왼쪽 : 설비별 불량률 차트 + 설비 목록 ( 불량률 높은 순 · 「설비 미지정」 줄 ) — 줄 · 막대를 누르면 오른쪽 상세
     - 오른쪽 : 그 설비의 유형별 불량 · 불량 목록 ( 「추정」 = 실적으로 추정한 설비 ) -->
<template>
    <div class="flex flex-col flex-1 min-h-0 text-gray-800 antialiased">
        <div class="flex flex-wrap items-center gap-2 px-3 py-2 mb-3 border border-gray-200 bg-gray-50/70 shrink-0">
            <span class="text-xs text-gray-500">발생일</span>
            <BaseDatePicker v-model="period" range class="w-64" />
            <BaseSelect v-model="search.line_code" :options="lineOptions" class="w-36" />
            <label class="inline-flex items-center gap-1.5 text-sm text-gray-600 cursor-pointer select-none whitespace-nowrap">
                <input type="checkbox" class="accent-blue-600" v-model="search.defect_only" true-value="1" false-value="" /> 불량 있는 설비만
            </label>
            <BaseButton variant="primary" :disabled="loading" @click="load">조회</BaseButton>
            <span class="ml-auto text-[11px] text-gray-400">공정 불량만 · 불량률 = 불량 수량 ÷ 같은 기간 그 설비의 실적 수량</span>
        </div>

        <!-- 요약 ( 높이 고정 ) -->
        <div class="grid grid-cols-4 gap-3 mb-3 shrink-0">
            <div v-for="c in cards" :key="c.label" class="h-[76px] px-4 py-3 rounded border border-gray-200 bg-white">
                <p class="text-xs text-gray-500">{{ c.label }}</p>
                <p class="mt-1 text-xl font-semibold tabular-nums" :class="c.cls">{{ c.value }}<span class="ml-1 text-sm font-normal text-gray-500">{{ c.unit }}</span></p>
            </div>
        </div>

        <div class="flex-1 min-h-0 grid grid-cols-2 gap-3">
            <!-- 왼쪽 : 차트 + 설비 목록 -->
            <div class="min-h-0 flex flex-col gap-3">
                <div class="h-56 shrink-0 px-3 py-2 rounded border border-gray-200 bg-white">
                    <p class="text-xs font-semibold text-gray-600">설비별 불량률 <span class="font-normal text-gray-400">( % · 상위 15 )</span></p>
                    <div class="h-[calc(100%-1.25rem)]"><BasicChart type="bar" :data="chartData" :options="chartOptions" /></div>
                </div>
                <div class="flex-1 min-h-0 border border-gray-200 rounded overflow-auto bg-white">
                    <table class="w-full table-fixed text-xs">
                        <colgroup><col /><col class="w-20" /><col class="w-20" /><col class="w-24" /><col class="w-20" /><col class="w-24" /></colgroup>
                        <thead class="bg-gray-50 text-gray-500 sticky top-0 z-[1]">
                            <tr>
                                <th class="px-2 py-1.5 text-left">설비</th>
                                <th class="px-2 py-1.5 text-right">불량 건수</th>
                                <th class="px-2 py-1.5 text-right">불량 수량</th>
                                <th class="px-2 py-1.5 text-right">생산 수량</th>
                                <th class="px-2 py-1.5 text-right">불량률</th>
                                <th class="px-2 py-1.5 text-left">많은 유형</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="!rows.length && !unassigned"><td colspan="6" class="px-2 py-6 text-center text-gray-400">{{ loading ? '불러오는 중…' : '이 기간에 공정 실적 · 불량이 없습니다.' }}</td></tr>
                            <tr v-for="r in rows" :key="r.equipment_idx" class="border-t cursor-pointer hover:bg-blue-50/50" :class="picked === r.equipment_idx ? 'bg-blue-50' : ''" @click="pick(r.equipment_idx)">
                                <td class="px-2 py-1.5 truncate" :title="`${r.equipment_name} [${r.equipment_code}]`">{{ r.equipment_name }} <span class="text-gray-400">{{ r.equipment_code }}</span><span v-if="r.line_name" class="ml-1 text-gray-400">· {{ r.line_name }}</span></td>
                                <td class="px-2 py-1.5 text-right tabular-nums">{{ r.defect_count || '' }}</td>
                                <td class="px-2 py-1.5 text-right tabular-nums" :class="r.defect_qty ? 'text-red-600 font-semibold' : 'text-gray-400'">{{ fmtNum(r.defect_qty) }}</td>
                                <td class="px-2 py-1.5 text-right tabular-nums">{{ fmtNum(r.prod_qty) }}</td>
                                <td class="px-2 py-1.5 text-right tabular-nums font-semibold" :class="rateClass(r.rate)">{{ r.rate === null ? '—' : `${r.rate}%` }}</td>
                                <td class="px-2 py-1.5 truncate text-gray-600">{{ r.top_type ?? '' }}</td>
                            </tr>
                            <tr v-if="unassigned" class="border-t cursor-pointer hover:bg-blue-50/50 text-gray-500" :class="picked === 0 ? 'bg-blue-50' : ''" @click="pick(0)">
                                <td class="px-2 py-1.5">설비 미지정 <span class="text-[11px]">( 설비를 정할 수 없던 불량 )</span></td>
                                <td class="px-2 py-1.5 text-right tabular-nums">{{ unassigned.defect_count }}</td>
                                <td class="px-2 py-1.5 text-right tabular-nums text-red-600">{{ fmtNum(unassigned.defect_qty) }}</td>
                                <td class="px-2 py-1.5 text-right">—</td>
                                <td class="px-2 py-1.5 text-right">—</td>
                                <td class="px-2 py-1.5 truncate">{{ unassigned.top_type ?? '' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- 오른쪽 : 상세 -->
            <div class="min-h-0 flex flex-col border border-gray-200 rounded bg-white overflow-hidden">
                <div v-if="picked === null" class="flex-1 flex items-center justify-center text-sm text-gray-400">왼쪽에서 설비를 고르세요.</div>
                <template v-else>
                    <div class="shrink-0 px-3 py-2 border-b bg-gray-50/70 text-sm font-semibold text-gray-700">{{ pickedName }} <span class="font-normal text-gray-400">· 불량 {{ detail.rows.length }}건</span></div>
                    <div class="shrink-0 px-3 py-2 border-b">
                        <p class="text-xs text-gray-500 mb-1">유형별 불량 수량</p>
                        <p v-if="!detail.types.length" class="text-xs text-gray-400">—</p>
                        <div v-for="t in detail.types" :key="t.name" class="flex items-center gap-2 text-xs py-0.5">
                            <span class="w-24 truncate">{{ t.name }}</span>
                            <div class="flex-1 h-2.5 rounded bg-gray-100 overflow-hidden"><div class="h-full rounded bg-red-400" :style="{ width: `${typeMax ? t.qty / typeMax * 100 : 0}%` }"></div></div>
                            <span class="w-20 text-right tabular-nums text-gray-600">{{ fmtNum(t.qty) }} · {{ t.count }}건</span>
                        </div>
                    </div>
                    <div class="flex-1 min-h-0 overflow-auto">
                        <table class="w-full table-fixed text-xs">
                            <colgroup><col class="w-28" /><col /><col class="w-28" /><col class="w-16" /><col class="w-20" /><col class="w-14" /></colgroup>
                            <thead class="bg-gray-50 text-gray-500 sticky top-0 z-[1]">
                                <tr>
                                    <th class="px-2 py-1.5 text-left">발생일시</th>
                                    <th class="px-2 py-1.5 text-left">품목 · 작업지시 · 공정</th>
                                    <th class="px-2 py-1.5 text-left">유형 · 사유</th>
                                    <th class="px-2 py-1.5 text-right">수량</th>
                                    <th class="px-2 py-1.5 text-center">검사자</th>
                                    <th class="px-2 py-1.5 text-center">설비</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-if="!detail.rows.length"><td colspan="6" class="px-2 py-6 text-center text-gray-400">{{ detailLoading ? '불러오는 중…' : '불량이 없습니다.' }}</td></tr>
                                <tr v-for="d in detail.rows" :key="d.defect_idx" class="border-t align-top">
                                    <td class="px-2 py-1.5 tabular-nums whitespace-nowrap">{{ d.occurred_at }}</td>
                                    <td class="px-2 py-1.5">
                                        <p class="truncate" :title="itemLabel(d)">{{ itemLabel(d) }}</p>
                                        <p class="truncate text-gray-400">{{ [d.wo_no, d.op_name, d.stage].filter(Boolean).join(' · ') }}</p>
                                    </td>
                                    <td class="px-2 py-1.5"><p class="truncate">{{ d.defect_type }}</p><p class="truncate text-gray-400" :title="d.reason">{{ d.reason }}</p></td>
                                    <td class="px-2 py-1.5 text-right tabular-nums text-red-600 font-semibold">{{ fmtNum(d.qty) }}</td>
                                    <td class="px-2 py-1.5 text-center truncate text-gray-500">{{ d.inspector }}</td>
                                    <td class="px-2 py-1.5 text-center">
                                        <span v-if="d.equipment_src === 'AUTO'" class="px-1 rounded bg-gray-100 text-gray-500" title="실적으로 추정한 설비입니다">추정</span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </template>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import AppLayout from '@core/Layouts/AppLayout.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import BasicChart from '@core/Components/Basic/BasicChart.vue';
import { useToast } from '@core/Composables/useToast';
import { fmtNum, itemLabel } from '@core/Utils/format';
import { todayYmd } from '@core/Utils/calendar';
import { COLORS, CHART } from '@core/Utils/colors';

defineOptions({ layout: AppLayout });
const { showFlash } = useToast();

// 기간 기본값 : 최근 3개월( 그 달 1일부터 ) ~ 오늘 — 분석 화면이라 불량유형분석처럼 길게
const threeMonthsAgo = () => { const d = new Date(); d.setDate(1); d.setMonth(d.getMonth() - 2); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-01`; };
const period = ref([threeMonthsAgo(), todayYmd()]);
const search = reactive({ line_code: '', defect_only: '' });
const lines  = ref([]);
const lineOptions = computed(() => [{ value: '', label: '라인 전체' }, ...lines.value]);

const rows       = ref([]);
const unassigned = ref(null);
const total      = ref({ defect_count: 0, defect_qty: 0, prod_qty: 0 });
const loading    = ref(false);
const cards = computed(() => {
    const t = total.value;
    const rate = t.prod_qty > 0 ? (t.defect_qty / t.prod_qty * 100).toFixed(2) : null;
    return [
        { label: '불량 건수', value: t.defect_count.toLocaleString(), unit: '건' },
        { label: '불량 수량', value: fmtNum(t.defect_qty), unit: '', cls: t.defect_qty ? 'text-red-600' : '' },
        { label: '생산 수량 ( 공정 실적 )', value: fmtNum(t.prod_qty), unit: '' },
        { label: '불량률', value: rate === null ? '—' : rate, unit: rate === null ? '' : '%', cls: rate !== null && Number(rate) > 0 ? 'text-red-600' : '' },
    ];
});
const rateClass = (r) => r === null ? 'text-gray-400' : (r >= 5 ? 'text-red-600' : (r > 0 ? 'text-amber-700' : 'text-gray-500'));

// ---- 차트 ( 가로 막대 · 불량률 높은 순 · 누르면 상세 ) ----
const chartRows = computed(() => rows.value.filter(r => r.rate !== null && r.rate > 0).slice(0, 15));
const chartData = computed(() => ({
    labels: chartRows.value.map(r => r.equipment_name),
    datasets: [{ label: '불량률', data: chartRows.value.map(r => r.rate), borderRadius: 4, borderSkipped: 'start', maxBarThickness: 18,
        backgroundColor: chartRows.value.map(r => picked.value === null || picked.value === r.equipment_idx ? CHART.orange : CHART.faded) }],
}));
const chartOptions = computed(() => ({
    responsive: true, maintainAspectRatio: false, animation: false, indexAxis: 'y',
    plugins: { legend: { display: false }, tooltip: { callbacks: { label: (c) => ` 불량률 ${c.parsed.x}%` } } },
    scales: {
        x: { beginAtZero: true, grid: { color: COLORS.gray200, drawTicks: false }, border: { display: false }, ticks: { color: COLORS.gray500, callback: (v) => `${v}%` } },
        y: { grid: { display: false }, border: { display: false }, ticks: { color: CHART.ink } },
    },
    onClick: (_e, els) => { if (els.length) pick(chartRows.value[els[0].index].equipment_idx); },
    onHover: (e, els) => { e.native.target.style.cursor = els.length ? 'pointer' : 'default'; },
}));

// ---- 상세 ----
const picked = ref(null);   // 설비 IDX · 0 = 미지정
const detail = reactive({ rows: [], types: [] });
const detailLoading = ref(false);
const typeMax = computed(() => Math.max(0, ...detail.types.map(t => t.qty)));
const pickedName = computed(() => picked.value === 0 ? '설비 미지정' : (rows.value.find(r => r.equipment_idx === picked.value)?.equipment_name ?? ''));

const params = () => Object.fromEntries(Object.entries({ from: period.value?.[0], to: period.value?.[1], ...search }).filter(([, v]) => v !== '' && v !== null && v !== undefined));

async function load() {
    if (!period.value?.[0] || !period.value?.[1]) { showFlash('기간을 고르세요.', true); return; }
    loading.value = true;
    try {
        const { data } = await window.axios.get(route('quality.equipDefect.summary'), { params: params() });
        rows.value = data.rows ?? [];
        unassigned.value = data.unassigned;
        total.value = data.total;
        if (picked.value !== null) pick(picked.value);
    } catch (e) {
        showFlash(e.response?.status === 422 ? Object.values(e.response.data.errors ?? {}).flat()[0] : '설비별 불량을 불러오지 못했습니다.', true);
    } finally {
        loading.value = false;
    }
}

async function pick(idx) {
    picked.value = idx;
    detailLoading.value = true;
    try {
        const { data } = await window.axios.get(route('quality.equipDefect.detail', idx), { params: params() });
        detail.rows = data.rows ?? [];
        detail.types = data.types ?? [];
    } catch (e) {
        showFlash('불량 목록을 불러오지 못했습니다.', true);
    } finally {
        detailLoading.value = false;
    }
}

onMounted(async () => {
    load();
    try { lines.value = (await window.axios.get(route('quality.equipDefect.formData'))).data.lines ?? []; } catch (e) { /* 선택지만 */ }
});
</script>
