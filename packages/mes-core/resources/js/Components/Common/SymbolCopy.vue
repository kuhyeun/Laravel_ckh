<!-- 기호 복사 ( 12-02 ) — 규격 라벨 옆 작은 단추 : 누르면 기호( 기본 Φ )를 클립보드에 → 칸에서 Ctrl+V
     라벨 칸 : FormField 의 label-extra 슬롯 · 표 머리 : 글자 옆에 그대로
     - 사내 IP( http )로 열면 navigator.clipboard 가 없을 수 있다 → 숨긴 입력 칸 + execCommand('copy') 로 한 번 더
     - 복사되면 단추 옆에 잠깐 「복사됨」
     - 높이 0 틀 + 가운데 맞춤 : 라벨 · 표 머리 줄 높이를 바꾸지 않는다 ( 전에는 단추 · 「복사됨」 때문에 1~2px 늘어 칸이 밀렸다 ) -->
<template>
    <span class="relative inline-flex items-center h-0 align-middle">
        <button type="button" class="inline-flex items-center gap-0.5 h-[18px] px-1 rounded border border-gray-300 bg-white text-[11px] leading-none font-semibold text-gray-600 hover:text-blue-700 hover:border-blue-300"
            :title="`${symbol} 를 복사합니다 — 칸에서 Ctrl+V 로 붙여 넣으세요`" @click.prevent.stop="copy">
            {{ symbol }}<ClipboardDocumentIcon class="w-3 h-3" />
        </button>
        <span v-if="done" class="absolute left-full ml-1 whitespace-nowrap text-[11px] leading-none font-normal text-green-600">복사됨</span>
    </span>
</template>

<script setup>
import { ref } from 'vue';
import { ClipboardDocumentIcon } from '@heroicons/vue/24/outline';

const props = defineProps({
    symbol: { type: String, default: 'Φ' },
});
const done = ref(false);
let timer = null;

function fallbackCopy(text) {
    const ta = document.createElement('textarea');
    ta.value = text;
    ta.setAttribute('readonly', '');
    ta.style.cssText = 'position:fixed;top:-1000px;opacity:0';
    document.body.appendChild(ta);
    ta.select();
    let ok = false;
    try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
    document.body.removeChild(ta);
    return ok;
}

async function copy() {
    let ok = false;
    try {
        if (navigator.clipboard?.writeText) { await navigator.clipboard.writeText(props.symbol); ok = true; }
    } catch (e) { ok = false; }
    if (!ok) ok = fallbackCopy(props.symbol);
    if (!ok) return;
    done.value = true;
    clearTimeout(timer);
    timer = setTimeout(() => { done.value = false; }, 1200);
}
</script>
