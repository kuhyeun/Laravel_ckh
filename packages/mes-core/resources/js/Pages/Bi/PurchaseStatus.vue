<!-- 경영분석 15002 구매현황 ( 12-23 ) — 입고 완료 기준 · 판은 Components/Bi/BiStatusBoard 공통 -->
<template>
    <BiStatusBoard kind="purchase" />
</template>

<script setup>
import AppLayout from '@core/Layouts/AppLayout.vue';
import BiStatusBoard from '@core/Components/Bi/BiStatusBoard.vue';

defineOptions({ layout: AppLayout });
</script>
