<!-- 라벨 미리보기 · 인쇄 ( LBL-02 · LBL-03 재인쇄 ) — 모달 본체
     - 미리보기는 발행 건마다 한 장 ( × 장수 ) / 인쇄는 장수만큼 같은 라벨을 이어서
     - [인쇄] = 인쇄 기록( label.printed ) → 브라우저 인쇄. 프린터( ZD230 등 ) 드라이버 용지를 라벨 크기( 100 × 72mm )로 맞춰 둔다
     - 인쇄용 사본은 body 바로 아래 · html.label-printing 이 붙어 있는 동안만 그것만 보인다 ( 거래명세서와 같은 방식 )
     - 용지 크기( @page )는 첫 라벨 양식 — 크기가 다른 양식을 섞어 고르면 알린다
     - [바코드 | A4] 토글 ( 12-04 ) : 기본 바코드( 라벨 프린터에 한 장씩 ) / A4 = A4 용지에 2 × N 으로 모아서 ( 장수만큼 · 칸마다 자르는 점선 · 안 들어가면 줄임 )
     - lotEdit ( 11-24 · 물품표 ) : LOT 라벨마다 위에 LOT 번호 · [번호 변경]( LotTitleEditor ) — 바꾸면 라벨의 LOT 칸이 바로 바뀐다
       바코드가 지금 LOT 번호와 다르면( 발행 당시 번호 ) 알리고 [새로 발행] ( onReissue — 지금 번호로 새 라벨 · 그 자리 교체 · 예전 라벨은 그대로 ) -->
<template>
    <div class="mt-3 text-sm flex flex-col min-h-0">
        <div class="flex items-center gap-3 pb-3 shrink-0">
            <span class="text-gray-500">{{ list.length }} 건 · {{ totalSheets }} 장 · {{ sizeText }}</span>
            <span v-if="a4" class="text-blue-700 text-xs">A4 {{ a4Pages.length }} 장 · 한 장에 {{ a4Layout.perPage }} 개 ( 2 × {{ a4Layout.rows }} ){{ a4Layout.scale < 1 ? ` · ${Math.round(a4Layout.scale * 100)}% 로 줄임` : '' }}</span>
            <span v-if="mixedSize" class="text-amber-700 text-xs">⚠ 크기가 다른 양식이 섞여 있습니다 — {{ a4 ? '가장 큰 크기 칸에 배치합니다' : '첫 양식 크기로 인쇄합니다' }}</span>
            <div class="flex-1"></div>
            <!-- 인쇄 방식 ( 12-04 ) : 바코드 = 라벨 프린터에 한 장씩( 기본 ) / A4 = A4 용지에 2 × N 으로 모아서 -->
            <div class="inline-flex rounded border border-gray-300 overflow-hidden text-xs" role="group" title="바코드 : 라벨 프린터에 한 장씩 · A4 : A4 용지에 2 × N 으로 모아서">
                <button type="button" class="px-3 py-1.5" :class="!a4 ? 'bg-blue-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50'" @click="a4 = false">바코드</button>
                <button type="button" class="px-3 py-1.5 border-l border-gray-300" :class="a4 ? 'bg-blue-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50'" @click="a4 = true">A4</button>
            </div>
            <BaseButton variant="primary" :disabled="loading || printing || !list.length" @click="print">인쇄</BaseButton>
            <BaseButton variant="secondary" @click="$emit('close')">닫기</BaseButton>
        </div>

        <p v-if="loading" class="py-8 text-center text-gray-400">불러오는 중…</p>

        <!-- A4 미리보기 : 인쇄될 A4 그대로 ( LOT 번호 변경은 「바코드」 보기에서 ) -->
        <div v-else-if="list.length && a4" class="flex-1 min-h-0 overflow-auto bg-gray-200 p-4 flex flex-col items-center gap-4">
            <p v-if="lotEdit" class="text-xs text-gray-500">LOT 번호 변경 · 새로 발행은 「바코드」 보기에서 합니다.</p>
            <div v-for="(page, pi) in a4Pages" :key="pi" class="label-a4-page shadow-md" :style="a4PageStyle">
                <div v-for="(l, i) in page" :key="i" class="label-a4-cell" :style="a4CellStyle">
                    <div :style="a4ScaleStyle"><LabelSheet :label="l" /></div>
                </div>
            </div>
        </div>

        <div v-else-if="list.length" class="flex-1 min-h-0 overflow-auto bg-gray-200 p-4 flex flex-wrap gap-4 justify-center content-start">
            <div v-for="(l, i) in list" :key="l.label_idx" class="flex flex-col items-center gap-1">
                <div v-if="lotEdit && l.lot_idx" class="w-full max-w-md px-2 py-1.5 rounded bg-white border border-gray-200 space-y-1">
                    <LotTitleEditor :lot-idx="l.lot_idx" @saved="lot => onRenamed(l.lot_idx, lot)" />
                    <p v-if="l.current_no && l.current_no !== l.barcode_no" class="flex items-center gap-2 text-[11px] text-amber-700">
                        <span class="flex-1">바코드는 발행 당시 번호( {{ l.barcode_no }} )입니다.</span>
                        <BaseButton v-if="onReissue" size="sm" variant="secondary" :disabled="reissuing === l.label_idx" @click="reissue(i, l)">{{ reissuing === l.label_idx ? '발행 중…' : '새로 발행' }}</BaseButton>
                    </p>
                </div>
                <LabelSheet :label="l" class="shadow-md" />
                <span class="text-xs text-gray-600">× {{ l.label_count }} 장</span>
            </div>
        </div>

        <Teleport to="body">
            <div class="label-print-area">
                <template v-if="a4">
                    <div v-for="(page, pi) in a4Pages" :key="pi" class="label-a4-page label-print-sheet" :style="a4PageStyle">
                        <div v-for="(l, i) in page" :key="i" class="label-a4-cell" :style="a4CellStyle">
                            <div :style="a4ScaleStyle"><LabelSheet :label="l" /></div>
                        </div>
                    </div>
                </template>
                <template v-else>
                    <template v-for="l in list" :key="l.label_idx">
                        <LabelSheet v-for="n in l.label_count" :key="n" :label="l" class="label-print-sheet" />
                    </template>
                </template>
            </div>
        </Teleport>
    </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue';
import { route } from 'ziggy-js';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import LabelSheet from '@core/Components/Label/LabelSheet.vue';
import LotTitleEditor from '@core/Components/Stock/LotTitleEditor.vue';
import { failMsg } from '@core/Composables/useFlash';
import { toastErrors } from '@core/Composables/useFormErrors';

const props = defineProps({
    labels:    { type: Array, default: null },    // 발행 직후 — 서버가 돌려준 인쇄용 데이터
    labelIdxs: { type: Array, default: () => [] }, // 재인쇄 — 이것으로 읽어 온다
    onPrinted: { type: Function, default: null },
    lotEdit:   { type: Boolean, default: false },  // LOT 번호 변경 ( 11-24 · 물품표 )
    onReissue: { type: Function, default: null },  // ( 라벨 ) → 새로 발행한 라벨의 인쇄 데이터
    onClosed:  { type: Function, default: null },  // 창이 닫힐 때 ( 닫기 · X · ESC 어느 쪽이든 — 부른 쪽 목록 새로 · 11-24 )
});
defineEmits(['close']);

const list     = ref(props.labels ?? []);
const loading  = ref(!props.labels);
const printing = ref(false);
const errorMsg = ref('');
toastErrors(errorMsg);   // 오류 문구는 Toast ( 12-11 )

const totalSheets = computed(() => list.value.reduce((n, l) => n + l.label_count, 0));

// LOT 번호를 바꾸면 그 LOT 라벨들의 LOT 칸을 바로 ( 바코드는 그대로 — [새로 발행] )
function onRenamed(lotIdx, lot) {
    list.value = list.value.map(l => l.lot_idx === lotIdx ? { ...l, lot_no: lot.lot_no, current_no: lot.lot_no } : l);
}
const reissuing = ref(null);
async function reissue(i, l) {
    reissuing.value = l.label_idx; errorMsg.value = '';
    try {
        const nl = await props.onReissue(l);
        if (nl) list.value.splice(i, 1, nl);
    } catch (e) {
        errorMsg.value = e.response?.data?.message || failMsg(e);
    } finally {
        reissuing.value = null;
    }
}
const first       = computed(() => list.value[0]);
const sizeText    = computed(() => first.value ? `${first.value.width_mm} × ${first.value.height_mm}mm` : '');
const mixedSize   = computed(() => list.value.some(l => l.width_mm !== first.value?.width_mm || l.height_mm !== first.value?.height_mm));

// ---- A4 모아 찍기 ( 12-04 ) — 2 열 × N 행 · 장수만큼 같은 라벨을 이어서 · 칸 = 가장 큰 라벨 크기 ----
//   A4 210 × 297mm · 둘레 여백 5mm → 라벨 2 개가 폭에 안 들어가면 같은 비율로 줄인다 · 행 수 = 남는 높이에 들어가는 만큼
const a4 = ref(false);   // 기본 = 바코드( 라벨 프린터 )
const A4_W = 210, A4_H = 297, A4_MARGIN = 5;
const a4Layout = computed(() => {
    const cw = Math.max(...list.value.map(l => Number(l.width_mm) || 100), 1);
    const ch = Math.max(...list.value.map(l => Number(l.height_mm) || 72), 1);
    const uw = A4_W - A4_MARGIN * 2, uh = A4_H - A4_MARGIN * 2;
    const scale = Math.min(1, uw / (cw * 2), uh / ch);
    const rows = Math.max(1, Math.floor(uh / (ch * scale) + 1e-6));
    return { cw, ch, scale, rows, perPage: rows * 2 };
});
const a4Pages = computed(() => {
    const all = list.value.flatMap(l => Array.from({ length: l.label_count || 1 }, () => l));
    const n = a4Layout.value.perPage, pages = [];
    for (let i = 0; i < all.length; i += n) pages.push(all.slice(i, i + n));
    return pages;
});
// A4 한 장 ( 높이는 1mm 덜 — 반올림으로 빈 장이 끼지 않게 )
const a4PageStyle = computed(() => ({
    width: `${A4_W}mm`, height: `${A4_H - 1}mm`, padding: `${A4_MARGIN}mm`,
    gridTemplateColumns: `repeat(2, ${a4Layout.value.cw * a4Layout.value.scale}mm)`,
    gridAutoRows: `${a4Layout.value.ch * a4Layout.value.scale}mm`,
}));
const a4CellStyle  = computed(() => ({ width: `${a4Layout.value.cw * a4Layout.value.scale}mm`, height: `${a4Layout.value.ch * a4Layout.value.scale}mm` }));
const a4ScaleStyle = computed(() => a4Layout.value.scale < 1 ? { transform: `scale(${a4Layout.value.scale})`, transformOrigin: 'top left' } : {});

// 용지 크기 = 라벨 크기 · 여백 0 ( A4 면 A4 )
let pageStyle = null;
function setPageSize() {
    if (!first.value) return;
    pageStyle ??= document.head.appendChild(document.createElement('style'));
    const size = a4.value ? 'A4 portrait' : `${first.value.width_mm}mm ${first.value.height_mm}mm`;
    pageStyle.textContent = `@media print { @page { size: ${size}; margin: 0; } }`;
}
watch(a4, setPageSize);   // 토글을 바꾸면 용지도 바로 ( Ctrl+P 로 찍어도 맞게 )

async function print() {
    printing.value = true; errorMsg.value = '';
    try {
        await window.axios.post(route('label.printed'), { label_idxs: list.value.map(l => l.label_idx) });
        props.onPrinted?.();
        setPageSize();
        window.print();
    } catch (e) {
        errorMsg.value = failMsg(e);
    } finally {
        printing.value = false;
    }
}

onMounted(async () => {
    document.documentElement.classList.add('label-printing');
    if (props.labels) return setPageSize();
    try {
        const { data } = await window.axios.get(route('label.history.sheets'), { params: { label_idxs: props.labelIdxs } });
        list.value = data.labels ?? [];
        if (!list.value.length) errorMsg.value = '인쇄할 라벨이 없습니다. ( 폐기된 라벨은 인쇄하지 않습니다 )';
        setPageSize();
    } catch (e) {
        errorMsg.value = failMsg(e);
    } finally {
        loading.value = false;
    }
});
onBeforeUnmount(() => {
    document.documentElement.classList.remove('label-printing');
    pageStyle?.remove();
    props.onClosed?.();
});
</script>

<style>
.label-print-area { display: none; }
@media print {
    html.label-printing, html.label-printing body { height: auto !important; min-height: 0 !important; overflow: visible !important; background: #fff !important; margin: 0 !important; }
    html.label-printing body > *:not(.label-print-area) { display: none !important; }
    html.label-printing .label-print-area { display: block; }
    html.label-printing .label-print-sheet { break-after: page; page-break-after: always; }
    html.label-printing .label-print-sheet:last-child { break-after: auto; page-break-after: auto; }
}
/* A4 모아 찍기 ( 12-04 ) — 칸마다 연한 점선 = 자르는 선 ( 테두리 없는 양식도 자를 수 있게 ) */
.label-a4-page { box-sizing: border-box; display: grid; align-content: start; justify-content: center; background: #fff; overflow: hidden; }
.label-a4-cell { box-sizing: border-box; overflow: hidden; outline: 0.1mm dashed #bbb; outline-offset: -0.05mm; }
</style>
