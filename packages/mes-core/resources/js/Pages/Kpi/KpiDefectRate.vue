<!-- KPI 10004 공정불량률 ( 12-22 · 샘플 — 예시 데이터 ) — 판은 KpiBoard 공통 · 정의는 kpiMock.KPI_DEFS.defect -->
<template>
    <KpiBoard kpi="defect" />
</template>

<script setup>
import AppLayout from '@core/Layouts/AppLayout.vue';
import KpiBoard from '@core/Components/Kpi/KpiBoard.vue';

defineOptions({ layout: AppLayout });
</script>
