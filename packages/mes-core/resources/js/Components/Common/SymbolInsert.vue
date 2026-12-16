<!-- 기호 넣기 ( 12-02 · 12-16 복사만 → 넣기 + 복사 ) — 규격 라벨 옆 작은 단추 : 누르면 기호( 기본 Φ )를 이 단추가 속한 칸의 커서 자리에 넣고 포커스 · 클립보드에도 복사
     다른 칸에 포커스가 있어도 늘 이 단추가 속한 칸에만 들어간다
     라벨 칸 : FormField 의 label-extra 슬롯 → 그 FormField 안의 입력 칸
     표 머리 : 글자 옆에 → 그 표에서 data-symbol-input 을 붙인 칸 중 마지막으로 누른 칸 ( 없으면 첫 빈 칸 · 빈 칸도 없으면 복사만 하고 안내 )
     - 글자를 친 것과 같은 input 이벤트를 보낸다 → v-model 그대로 · SpecPicker 는 목록이 열리며 그 글자로 찾는다
     - 누를 때 포커스를 뺏지 않는다 ( mousedown.prevent — 커서 자리 유지 · 칸을 떠날 때의 확정이 먼저 일어나지 않게 )
     - 높이 0 틀 + 가운데 맞춤 : 라벨 · 표 머리 줄 높이를 바꾸지 않는다 -->
<template>
    <span ref="root" class="relative inline-flex items-center h-0 align-middle">
        <button type="button" tabindex="-1" class="inline-flex items-center gap-0.5 h-[18px] px-1 rounded border border-gray-300 bg-white text-[11px] leading-none font-semibold text-gray-600 enabled:hover:text-blue-700 enabled:hover:border-blue-300 disabled:opacity-50"
            :disabled="disabled" :title="`${symbol} 를 칸에 넣고 복사합니다`" @mousedown.prevent @click.prevent.stop="insert">
            {{ symbol }}<ClipboardDocumentIcon class="w-3 h-3" />
        </button>
        <span v-if="done" class="absolute left-full ml-1 whitespace-nowrap text-[11px] leading-none font-normal text-green-600">복사됨</span>
    </span>
</template>

<script setup>
import { ref, onMounted, onBeforeUnmount } from 'vue';
import { ClipboardDocumentIcon } from '@heroicons/vue/24/outline';
import { useToast } from '@core/Composables/useToast';

const props = defineProps({
    symbol:   { type: String,  default: 'Φ' },
    disabled: { type: Boolean, default: false },
});
const { showFlash } = useToast();
const root = ref(null);

// 표 머리 : 마지막으로 누른 칸을 기억한다
const MARK = '[data-symbol-input]';
let table = null;
let last  = null;
const onFocusIn = (e) => { if (e.target.matches?.('input') && e.target.closest(MARK)) last = e.target; };
onMounted(() => {
    if (!root.value.closest('th')) return;
    table = root.value.closest('table');
    table?.addEventListener('focusin', onFocusIn);
});
onBeforeUnmount(() => table?.removeEventListener('focusin', onFocusIn));

const usable = (el) => !!el && el.isConnected && !el.disabled && !el.readOnly;
function target() {
    if (!table) return root.value.closest('[data-form-field]')?.querySelector('input:not([type=checkbox]):not([type=radio])');
    if (usable(last)) return last;
    const cells = [...table.querySelectorAll(MARK)].map(el => el.matches('input') ? el : el.querySelector('input')).filter(usable);
    if (!cells.length) return null;
    const empty = cells.find(el => el.value === '');
    if (!empty) showFlash(`${props.symbol} 를 복사했습니다. 넣을 칸을 누르고 Ctrl+V 로 붙여 넣으세요`);
    return empty;
}

// 클립보드에도 — 사내 IP( http )로 열면 navigator.clipboard 가 없어 copy 이벤트로 한 번 더 ( 포커스를 옮기지 않는다 )
const done = ref(false);
let timer = null;
function copyByEvent() {
    const put = (e) => { e.clipboardData.setData('text/plain', props.symbol); e.preventDefault(); e.stopImmediatePropagation(); };
    document.addEventListener('copy', put, true);
    try { return document.execCommand('copy'); } catch (e) { return false; } finally { document.removeEventListener('copy', put, true); }
}
async function copy() {
    let ok = copyByEvent();
    if (!ok) {
        try { await navigator.clipboard.writeText(props.symbol); ok = true; } catch (e) { ok = false; }
    }
    if (!ok) return;
    done.value = true;
    clearTimeout(timer);
    timer = setTimeout(() => { done.value = false; }, 1200);
}

function insert() {
    copy();
    const el = target();
    if (!usable(el)) return;
    el.focus();
    const from = el.selectionStart ?? el.value.length;
    const to   = el.selectionEnd ?? from;
    if (el.maxLength > 0 && el.value.length - (to - from) + props.symbol.length > el.maxLength) return;
    el.setRangeText(props.symbol, from, to, 'end');
    el.dispatchEvent(new Event('input', { bubbles: true }));
}
</script>
