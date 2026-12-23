<!-- 경영분석 15001 판매현황 ( 12-23 ) — 출하 완료 기준 · 판은 Components/Bi/BiStatusBoard 공통 -->
<template>
    <BiStatusBoard kind="sales" />
</template>

<script setup>
import AppLayout from '@core/Layouts/AppLayout.vue';
import BiStatusBoard from '@core/Components/Bi/BiStatusBoard.vue';

defineOptions({ layout: AppLayout });
</script>
