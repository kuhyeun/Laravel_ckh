// 그리드 열 공통 규칙 ( DataGrid 가 모든 화면 열에 적용 — 11-09 )
//   1) 글자 열은 넘치면 … ( ellipsis ) — 숫자 열( align: 'right' )과 renderer 열은 빼고 · 열에 ellipsis: false 를 주면 끈다
//   2) 비어 있을 수 있는 칸( 규격 · 재질 )은 "-" — 열 이름이 DASH_FIELDS 이거나 dash: true 인 열 · dash: false 로 끈다
//      엑셀로 내보낼 때는 "-" 대신 빈 칸 ( excel.js 가 _dash 를 본다 )

//   3) 삭제한 사용자 이름( 「홍길동 (삭제)」 · 12-01 )은 빨간색 — 모든 글자 열 ( renderer 열 · deletedMark: false 열은 빼고 )
//      그리드 칸은 브라우저 글자 강조( useDeletedUserMark )가 칠해지지 않아 여기서 칠한다 · 엑셀은 태그를 걷어내 글자만
import { usePage } from '@inertiajs/vue3';
import { escapeHtml } from '@core/Utils/gridTree';

export const DASH_FIELDS = new Set(['item_spec', 'item_material', 'spec', 'material']);

const isEmpty = (v) => v === null || v === undefined || v === '';
const DELETED_RED = '#dc2626';
const deletedNames = () => {
    try { return (usePage().props.deletedUserNames ?? []).filter(n => typeof n === 'string' && n); } catch (e) { return []; }
};
// html 안의 삭제한 사용자 이름을 빨간 글자로 ( 이름은 escape 한 모양으로 찾는다 )
function markDeleted(html) {
    if (typeof html !== 'string' || !html.includes('(삭제)')) return html;
    let out = html;
    for (const n of deletedNames()) {
        const e = escapeHtml(n);
        if (out.includes(e)) out = out.split(e).join(`<span style="color:${DELETED_RED}">${e}</span>`);
    }
    return out;
}

export function decorateColumn(col) {
    const c = { ...col };
    if (c.ellipsis === undefined && c.align !== 'right' && !c.renderer) c.ellipsis = true;

    // 삭제한 사용자 표시 — escapeHTML 열은 여기서 글자를 escape 하고 TUI escape 는 끈다( 빨간 span 이 글자로 보이지 않게 )
    if (!c.renderer && c.deletedMark !== false && !c._deleted) {
        const inner = c.formatter;
        const esc = !!c.escapeHTML;
        c.formatter = (p) => {
            const out = inner ? inner(p) : p.value;
            if (isEmpty(out)) return out;
            const html = esc ? escapeHtml(String(out)) : out;
            return markDeleted(html);
        };
        if (esc) c.escapeHTML = false;
        c._deleted = true;
        c._rawFormatter = inner ?? null;   // 엑셀은 원래 formatter · escape 그대로 ( excel.js — 숫자가 글자로 바뀌지 않게 )
        c._rawEsc = esc;
    }
    delete c.deletedMark;

    const dash = c.dash ?? DASH_FIELDS.has(c.name);
    delete c.dash;
    if (dash && !c._dash) {
        const inner = c.formatter;
        c.formatter = (p) => {
            if (!inner) return isEmpty(p.value) ? '-' : p.value;
            const out = inner(p);
            return isEmpty(out) ? '-' : out;
        };
        c._dash = true;
    }
    return c;
}

export const decorateColumns = (cols) => (cols ?? []).map(decorateColumn);
