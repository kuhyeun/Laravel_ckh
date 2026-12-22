<!-- KPI 10005 제조리드타임 ( 12-22 · 샘플 — 예시 데이터 ) — 판은 KpiDashboard 공통( 새 모양 · 12-22 — KPI 마다 몇 칸이 다르다 ) · 정의는 kpiMock.KPI_DEFS.leadtime -->
<template>
    <KpiDashboard kpi="leadtime" />
</template>

<script setup>
import AppLayout from '@core/Layouts/AppLayout.vue';
import KpiDashboard from '@core/Components/Kpi/KpiDashboard.vue';

defineOptions({ layout: AppLayout });
</script>
