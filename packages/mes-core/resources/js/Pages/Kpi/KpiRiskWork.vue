<!-- KPI 10001 위험작업 건수 ( 12-22 · 샘플 — 예시 데이터 ) — 판은 KpiBoard 공통 · 정의는 kpiMock.KPI_DEFS.risk -->
<template>
    <KpiBoard kpi="risk" />
</template>

<script setup>
import AppLayout from '@core/Layouts/AppLayout.vue';
import KpiBoard from '@core/Components/Kpi/KpiBoard.vue';

defineOptions({ layout: AppLayout });
</script>
