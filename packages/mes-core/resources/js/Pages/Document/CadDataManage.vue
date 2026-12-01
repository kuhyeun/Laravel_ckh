<!-- CAD DATA 관리 ( 12-01 · DATA 관리 ) — 품목별 CAD 파일 · 화면은 ItemDataPanel 을 같이 쓴다 ( CAD · NC 는 제목 · 데이터만 다르다 ) -->
<template>
    <ItemDataPanel kind="CAD" />
</template>

<script setup>
import AppLayout from '@core/Layouts/AppLayout.vue';
import ItemDataPanel from '@core/Components/Document/ItemDataPanel.vue';

defineOptions({ layout: AppLayout });
</script>
