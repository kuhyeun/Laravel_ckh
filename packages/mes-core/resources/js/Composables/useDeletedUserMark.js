// 삭제한 사용자 이름 빨간색 ( 12-01 ) — 화면 어디서든( 목록 · 상세 · 모달 · 이력 줄 ) 「홍길동 (삭제)」 글자를 빨갛게
//   서버가 삭제할 때 이름 자체에 「 (삭제)」를 붙여 두고( User::markDeleted ) 그 이름 목록을 준다( page.props.deletedUserNames )
//   화면은 DOM 을 바꾸지 않고 브라우저 글자 강조( CSS Custom Highlight API · ::highlight(deleted-user) )로 칠한다
//     → Vue 가 그린 글자 노드를 건드리지 않아 화면 갱신이 깨지지 않는다 · 지원 안 하는 브라우저는 「 (삭제)」 글자만 보인다
//   AppLayout 이 한 번 부른다 ( 화면이 바뀌거나 그려지면 잠깐 뒤 다시 찾는다 )
import { onMounted, onUnmounted, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';

const NAME = 'deleted-user';

export function useDeletedUserMark() {
    const page = usePage();
    const supported = typeof CSS !== 'undefined' && 'highlights' in CSS && typeof Highlight !== 'undefined';
    let observer = null;
    let timer = null;

    function names() {
        return (page.props.deletedUserNames ?? []).filter(n => typeof n === 'string' && n.length > 0);
    }

    function paint() {
        timer = null;
        const list = names();
        if (!list.length) { CSS.highlights.delete(NAME); return; }
        const ranges = [];
        const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT, {
            // 「(삭제)」가 들어간 글자만 본다 ( 대부분 바로 건너뜀 ) · 입력칸 · 스크립트 안은 빼고
            acceptNode: (n) => n.nodeValue && n.nodeValue.includes('(삭제)') && !n.parentElement?.closest('script,style,textarea,input')
                ? NodeFilter.FILTER_ACCEPT : NodeFilter.FILTER_REJECT,
        });
        for (let node = walker.nextNode(); node; node = walker.nextNode()) {
            const text = node.nodeValue;
            for (const name of list) {
                let at = text.indexOf(name);
                while (at !== -1) {
                    const r = new Range();
                    r.setStart(node, at);
                    r.setEnd(node, at + name.length);
                    ranges.push(r);
                    at = text.indexOf(name, at + name.length);
                }
            }
        }
        CSS.highlights.set(NAME, new Highlight(...ranges));
    }
    // 그려지는 동안 여러 번 바뀌어도 한 번만 ( 0.25초 모아서 )
    function schedule() {
        if (timer === null) timer = setTimeout(paint, 250);
    }

    onMounted(() => {
        if (!supported) return;
        observer = new MutationObserver(schedule);
        observer.observe(document.body, { childList: true, subtree: true, characterData: true });
        schedule();
    });
    onUnmounted(() => {
        observer?.disconnect();
        if (timer !== null) clearTimeout(timer);
    });
    watch(() => page.props.deletedUserNames, () => supported && schedule());
}
