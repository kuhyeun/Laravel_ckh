// 스캔 칸 포커스 지키기 ( 12-03 · MaterialIssuePanel 에서 꺼냄 — 외주 출고 자재 등 같이 쓴다 )
//   스캐너는 포커스가 있는 곳에 글자를 넣는다. 포커스가 빠져 있으면 찍어도 아무 일이 없다
//   되돌리는 때 : 포커스가 아무 데도 없거나( 빈 곳을 누름 ) 이 영역 안의 입력 칸이 아닌 것( 단추 · ✕ 등 )에 있을 때
//   그대로 두는 때 : 다른 입력 칸( 수량 · 비고 · 일시 … )에 있을 때 · 알림창이 떠 있을 때 · 이 영역 밖의 것( 달력 펼침 · 위에 뜬 창 등 )에 있을 때
//   inputRef = BaseInput ref ( .el = input ) · rootFn = 지킬 영역 요소를 돌려주는 함수 · active = 켜는 조건( 함수 )
import { watch, onBeforeUnmount } from 'vue';

const isEditable = (el) => !!el && (el.isContentEditable || el.tagName === 'TEXTAREA' || el.tagName === 'SELECT'
    || (el.tagName === 'INPUT' && !['checkbox', 'radio', 'button', 'submit', 'reset', 'file'].includes(el.type)));
const EVENTS = ['focusout', 'mouseup', 'touchend'];

export function useScanFocusGuard(inputRef, rootFn, active = () => true) {
    function keep() {
        setTimeout(() => {   // 누른 것으로 포커스가 옮겨 간 뒤에 본다
            const input = inputRef.value?.el ?? inputRef.value;
            if (!active() || !input || input.disabled || !input.offsetParent) return;
            if (document.querySelector('.swal2-container')) return;   // 알림 · 확인창
            const a = document.activeElement;
            if (a === input || isEditable(a)) return;
            const root = rootFn();
            // 영역 밖이면 그대로 — 다만 영역을 감싼 상자( 모달 본체 등 · 빈 곳을 누르면 거기로 포커스가 간다 )는 빈 곳으로 본다 ( 12-03 )
            if (a && a !== document.body && !root?.contains(a) && !a.contains(root)) return;
            input.focus({ preventScroll: true });
        }, 0);
    }
    let on = false;
    function set(v) {
        v = !!v;
        if (v === on) return;
        on = v;
        EVENTS.forEach(ev => document[v ? 'addEventListener' : 'removeEventListener'](ev, keep, true));
        window[v ? 'addEventListener' : 'removeEventListener']('focus', keep);
        if (v) keep();
    }
    watch(active, set, { immediate: true, flush: 'post' });
    onBeforeUnmount(() => set(false));
    return { keepScanFocus: keep };
}
