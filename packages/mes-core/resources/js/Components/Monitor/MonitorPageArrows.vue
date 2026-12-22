<!-- 모니터링 장 넘김 화살표 ( 12-22 ) — 쪽 표시( 1 / 2 ) 오른쪽 · 누르면 앞 · 뒤 장 · 자동 넘김 시간은 그때부터 다시 ( useSlideTimer step ) -->
<template>
    <span class="mpa">
        <button type="button" title="앞 장" @click="emit('step', -1)"><ChevronLeftIcon /></button>
        <button type="button" title="다음 장" @click="emit('step', 1)"><ChevronRightIcon /></button>
    </span>
</template>

<script setup>
import { ChevronLeftIcon, ChevronRightIcon } from '@heroicons/vue/24/outline';

const emit = defineEmits(['step']);
</script>

<style scoped>
.mpa { display: inline-flex; align-items: center; gap: 0.3vh; margin-left: 0.6vh; }
.mpa button { display: inline-flex; align-items: center; justify-content: center; width: 2.4vh; height: 2.4vh; border-radius: 0.6vh; border: 1px solid var(--m-border); background: transparent; color: var(--m-sub); cursor: pointer; transition: background 0.2s, color 0.2s; }
.mpa button:hover { background: var(--m-border-soft); color: var(--m-text); }
.mpa button svg { width: 1.5vh; height: 1.5vh; stroke-width: 2.4; }
</style>
