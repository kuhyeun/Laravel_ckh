<!-- 문서 한 장 ( A4 · 11-18 ) — 문서 양식의 배치대로 : 머리 영역( 격자 ) + 품목 표 + 아래 영역( 격자 )
     - 장 = 용지 그대로( 세로 210 × 297 · 가로 297 × 210 ) · 여백은 안쪽 padding ( 인쇄는 @page margin 0 — DocPages )
     - 품목 표 : 줄 높이 · 한 장 줄 수 고정 ( 빈 줄도 그린다 ) · 합계 줄 = 문서 전체 합계 ( 열마다 비움 · 글자 · 더하기 — 12-14 · docDesign sumRowCells )
       줄바꿈 열( wrap · 11-24 ) : 칸 안에서 아랫줄로 · 줄마다 높이 = page.heights ( paginate ) · 표 영역 높이는 늘 같다( 아래 영역 위치 고정 )
     - editable : 편집 화면 — 머리 · 아래 칸을 누르면 pick( 영역, 칸, 이벤트 ) · 표를 누르면 pick( 'table' ) · active 영역에 테두리
     - 도장( design.stamps · 11-25 ) : 장 위에 떠 있는 그림 — 장 왼쪽 위( 여백 포함 ) 기준 mm · 모든 장에 같은 자리 ( StampLayer )
       stampEdit : 편집 화면의 「도장」 탭 — 끌어서 옮기기 · 크기 ( 칸 고르기는 끈다 ) · 누른 도장은 stamp-select( id ) -->
<template>
    <div class="ds" :style="{ width: `${size.w}mm`, height: `${size.h}mm`, padding: `${design.margin_mm}mm` }">
        <div class="ds-zone" :class="{ 'ds-active': editable && active === 'head' }">
            <DocGrid :design="design.head" :values="values" :editable="editable" :selected="active === 'head' ? selected : null" @pick="(t, e) => $emit('pick', 'head', t, e)" />
        </div>

        <div class="ds-zone ds-table-zone" :class="{ 'ds-active': editable && active === 'table', 'ds-click': editable }" :style="{ height: `${zoneH}mm` }" @click="editable && $emit('pick', 'table')">
            <table class="ds-table" :style="{ fontSize: `${design.table.size}pt` }">
                <colgroup><col v-for="(c, i) in design.table.columns" :key="i" :style="{ width: `${widths[i]}%` }"></colgroup>
                <tbody>
                <tr class="ds-head" :style="{ height: `${design.table.head_h_mm}mm` }">
                    <td v-for="(c, i) in design.table.columns" :key="i">{{ c.label }}</td>
                </tr>
                <tr v-for="(l, r) in page.rows" :key="r" :style="{ height: `${page.heights?.[r] ?? design.table.row_h_mm}mm` }">
                    <td v-for="(c, i) in design.table.columns" :key="i" :style="{ textAlign: c.align }">
                        <!-- 코드 열 ( 11-26 · 공정 코드 ) : QR · 바코드 -->
                        <div v-if="c.code" class="ds-code" :style="{ height: `${page.heights?.[r] ?? design.table.row_h_mm}mm` }">
                            <template v-if="l">
                                <div class="ds-code-box" :style="{ height: `${codeSize(c).h}%` }">   <!-- 크기 가로 · 세로 % ( 11-26 ) -->
                                    <div v-if="c.code !== 'BARCODE'" class="ds-qr" :style="{ width: `${codeSize(c).w}%` }"><QrCode v-if="codeOfLine(l, 'QR')" :value="codeOfLine(l, 'QR')" /></div>
                                    <div v-else-if="codeOfLine(l, 'BARCODE')" class="ds-bar" :style="{ width: `${codeSize(c).w}%` }"><Barcode :value="codeOfLine(l, 'BARCODE')" height="100%" /></div>
                                </div>
                                <span v-if="c.show_no" class="ds-code-no">{{ codeOfLine(l, 'BARCODE') }}</span>
                            </template>
                        </div>
                        <div v-else-if="c.wrap" class="ds-wrap" :style="{ maxHeight: `${page.heights?.[r] ?? design.table.row_h_mm}mm` }">{{ lineValue(docType, l, c.field) }}</div>
                        <div v-else class="ds-clip">{{ lineValue(docType, l, c.field) }}</div>
                    </td>
                </tr>
                <!-- 합계 줄 ( 12-14 설정 — 열마다 비움 · 글자 · 더하기 · 마지막 장만이면 앞 장은 빈 줄로 자리만 ) -->
                <template v-if="design.table.sum === 'Y'">
                    <tr v-if="sumShown" class="ds-sum" :style="{ height: `${design.table.row_h_mm}mm` }">
                        <td v-for="(s, i) in sumCells" :key="i" :colspan="s.span" :style="{ textAlign: s.align }">{{ s.text }}</td>
                    </tr>
                    <tr v-else :style="{ height: `${design.table.row_h_mm}mm` }">
                        <td v-for="(c, i) in design.table.columns" :key="i"></td>
                    </tr>
                </template>
                </tbody>
            </table>
        </div>

        <div class="ds-zone" :class="{ 'ds-active': editable && active === 'foot' }">
            <DocGrid :design="design.foot" :values="values" :editable="editable" :selected="active === 'foot' ? selected : null" @pick="(t, e) => $emit('pick', 'foot', t, e)" />
        </div>

        <StampLayer :stamps="design.stamps" :width-mm="size.w" :height-mm="size.h" :images="images" :editable="stampEdit" :selected="stampSel" @select="id => $emit('stamp-select', id)" />
    </div>
</template>

<script setup>
import { computed } from 'vue';
import DocGrid from '@core/Components/Doc/DocGrid.vue';
import StampLayer from '@core/Components/Common/StampLayer.vue';
import { PAGE, lineValue, sumRowCells, codeOfLine } from '@core/Components/Doc/docDesign';
import QrCode from '@core/Components/Label/QrCode.vue';
import Barcode from '@core/Components/Label/Barcode.vue';
import { columnWidths } from '@core/Components/Doc/measureLines';
const codeSize = (c) => { const p = (v) => { const n = Number(v); return n >= 20 && n <= 100 ? n : null; }; const s = p(c?.scale) ?? 100; return c?.code === 'BARCODE' ? { w: p(c?.scale_w) ?? s, h: p(c?.scale_h) ?? s } : { w: s, h: s }; };   // 코드 크기 가로 · 세로 % ( 11-26 · 기본 100 )

const props = defineProps({
    docType:     { type: String, required: true },
    design:      { type: Object, required: true },
    orientation: { type: String, default: 'P' },
    page:        { type: Object, required: true },   // paginate() 한 장 : { doc, fields, no, of, rows }
    images:      { type: Object, default: () => ({}) },   // { logo, seal } data URI — 도장의 자사 그림
    editable:    { type: Boolean, default: false },
    active:      { type: String, default: null },    // head · table · foot
    selected:    { type: Object, default: null },    // Set< 'r:c' > ( active 영역의 )
    stampEdit:   { type: Boolean, default: false },  // 도장 끌기 ( 편집 화면 · 11-25 )
    stampSel:    { type: String, default: null },    // 고른 도장 id
});
defineEmits(['pick', 'stamp-select']);

const size   = computed(() => PAGE[props.orientation] ?? PAGE.P);
const values = computed(() => ({ ...props.page.fields, page_no: `${props.page.no} / ${props.page.of}` }));
const widths = computed(() => columnWidths(props.design.table.columns));
// 합계 줄 ( 12-14 ) — 칸 · 이 장에 보이는지
const sumCells = computed(() => sumRowCells(props.docType, props.design.table, props.page.doc.lines));
const sumShown = computed(() => props.design.table.sum_pages !== 'LAST' || props.page.no === props.page.of);
// 표 영역 높이 = 머리글 + 줄 높이 × 한 장 줄 수 ( + 합계 ) — 줄바꿈으로 줄 높이가 달라도 늘 같다
const zoneH = computed(() => {
    const t = props.design.table;
    return (Number(t.head_h_mm) || 0) + (Number(t.row_h_mm) || 0) * ((Number(t.rows_per_page) || 1) + (t.sum === 'Y' ? 1 : 0));
});
</script>

<style scoped>
.ds { position: relative; box-sizing: border-box; display: flex; flex-direction: column; overflow: hidden; background: #fff; color: #111;
    font-family: 'Malgun Gothic', 'Apple SD Gothic Neo', sans-serif; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
.ds-zone { flex: none; position: relative; }
.ds-table-zone { overflow: hidden; }
.ds-table { width: 100%; border-collapse: collapse; table-layout: fixed; line-height: 1.2; }
.ds-table td { border: 0.25mm solid #222; padding: 0 1.2mm; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
.ds-head td { text-align: center; font-weight: 600; background: #f3f4f6; }
.ds-sum td { font-weight: 700; border-top-width: 0.5mm; }
.ds-code { height: 100%; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 0.5mm; padding: 1mm 0; box-sizing: border-box; overflow: hidden; }
.ds-code-box { flex: 0 1 auto; min-height: 0; width: 100%; display: flex; align-items: center; justify-content: center; }
.ds-qr { height: 100%; }
.ds-bar { height: 100%; }
/* 바코드 svg 높이 — JsBarcode 가 svg style( height )을 덮어써 비율대로 작아지며 위에 붙던 것 ( 11-26 · 라벨 양식과 같게 ) */
.ds-bar :deep(svg) { width: 100%; height: 100% !important; }
.ds-code-no { flex: none; font-size: 7pt; font-weight: 600; line-height: 1; }
.ds-clip { overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
.ds-wrap { overflow: hidden; white-space: pre-line; overflow-wrap: anywhere; word-break: keep-all; padding: 0.8mm 0; box-sizing: border-box; }   /* measureLines 와 같게 */

/* 편집 화면 : 고른 영역 */
.ds-click { cursor: pointer; }
.ds-active::after { content: ''; position: absolute; inset: -0.6mm; border: 0.5mm solid #2563eb; pointer-events: none; }
</style>
