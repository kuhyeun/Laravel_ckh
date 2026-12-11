// 입력 오류 알림 ( 공통 · 12-11 ) — 칸 아래 빨간 글씨 대신 Toast + 첫 오류 칸에 포커스
//   - FormField · FieldError 가 오류가 생길 때 field(el, label, text) 로 알린다
//   - useFormErrors · 화면이 칸 없는 문구를 message(text) 로 알린다
//   - 같은 순간( 한 tick )에 들어온 것을 모아 Toast 한 번 : 화면에서 가장 위 칸 문구 ( 외 n칸 ) + 칸 없는 문구
//   - 포커스 : 가장 위 오류 칸 안의 첫 입력 요소 ( input · select · textarea · button · tabindex )
import { nextTick, ref } from 'vue';
import { useToastStore } from '@core/Stores/toastStore';

const FOCUSABLE = 'input:not([type=hidden]):not([disabled]), select:not([disabled]), textarea:not([disabled]), button:not([disabled]), [tabindex]:not([tabindex="-1"])';

// 422 를 받을 때마다 +1 ( bootstrap.js axios ) — 오류 문구가 지난번과 같아도 FormField · FieldError 가 다시 알리게
export const errorSeq = ref(0);
export function bumpErrorSeq() { errorSeq.value++; }

let fields   = [];   // { el, label, text }
let messages = [];
let queued   = false;

function schedule() {
    if (queued) return;
    queued = true;
    nextTick(() => setTimeout(flush, 0));   // 같은 저장에서 나온 오류를 다 모은 뒤
}

function visible(el) {
    return el && el.isConnected && (el.offsetParent !== null || el.getClientRects().length > 0);
}

function flush() {
    queued = false;
    // 문구는 지금 값으로 다시 읽는다 ( 422 신호가 화면이 errors 를 바꾸기 전에 와도 지난 오류를 알리지 않게 )
    let fs = fields.map(f => ({ ...f, text: typeof f.text === 'function' ? f.text() : f.text })).filter(f => f.text && f.el?.isConnected);
    // 창( 모달 )이 떠 있으면 맨 위 창 안의 칸만 ( 뒤 화면 칸에 포커스가 가지 않게 )
    const overlays = [...document.querySelectorAll('.modal-overlay')].filter(o => o.getClientRects().length > 0);   // 내려 둔 창 제외
    const top = overlays[overlays.length - 1];
    if (top) fs = fs.filter(f => top.contains(f.el));
    const ms = [...new Set(messages.map(m => (typeof m === 'function' ? m() : m)).filter(Boolean))];
    fields = [];
    messages = [];
    if (!fs.length && !ms.length) return;

    // 화면 순서 ( 문서 위 → 아래 ) · 보이는 칸 먼저
    fs.sort((a, b) => {
        const va = visible(a.el), vb = visible(b.el);
        if (va !== vb) return va ? -1 : 1;
        return a.el.compareDocumentPosition(b.el) & Node.DOCUMENT_POSITION_FOLLOWING ? -1 : 1;
    });

    const lines = [];
    if (fs.length) {
        const f = fs[0];
        const more = new Set(fs.filter(x => x.el !== f.el).map(x => x.el)).size;
        lines.push(`${f.label ? `${f.label} : ` : ''}${f.text}${more ? ` ( 외 ${more}칸 )` : ''}`);
        const target = visible(f.el) ? [...f.el.querySelectorAll(FOCUSABLE)].find(visible) : null;
        if (target) {
            target.focus({ preventScroll: true });
            target.scrollIntoView({ block: 'nearest' });
        }
    }
    lines.push(...ms.filter(m => !lines.includes(m)));
    useToastStore().push(lines.join('\n'), 'error');
}

// text : 문구 또는 () => 문구 ( 알릴 때 다시 읽는다 )
export function field(el, label, text) {
    if (!el || !text) return;
    fields.push({ el, label, text });
    schedule();
}

// text : 문구 또는 () => 문구
export function message(text) {
    if (!text) return;
    messages.push(text);
    schedule();
}

export default { field, message };
