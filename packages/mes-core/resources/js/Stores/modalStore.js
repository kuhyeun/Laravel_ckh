import { defineStore } from 'pinia';
import { shallowRef } from 'vue';
import { showAlert } from '@core/Utils/message';

export const useModalStore = defineStore('modal', {
  // state: 모달들을 배열(스택)으로 관리합니다.
  state: () => ({
    modals: [],
    _nextId: 0,
    _seq: 0,    // 쌓인 순서( z ) · 최소화 묶음 번호( min )를 매긴다
  }),

  getters: {
    // 떠 있는 창( 최소화 뺌 ) — 아래에서 위로. 배열 순서가 아니라 z 로 본다 ( 다시 올린 창이 맨 위로 온다 )
    active: (state) => state.modals.filter(m => !m.min).sort((a, b) => a.z - b.z),
    // 맨 위 창 ( 닫히는 중 · 최소화 뺌 )
    top() { return this.active.filter(m => !m.closing).at(-1) ?? null; },
    // 최소화한 묶음 ( 12-07 ) — 겹쳐 뜬 창은 한 묶음 · 이름은 맨 위 창
    minimized(state) {
      const map = new Map();
      for (const m of state.modals.filter(m => m.min && !m.closing).sort((a, b) => a.z - b.z)) {
        map.set(m.min, { id: m.min, title: m.props?.modalTitle || '창', count: (map.get(m.min)?.count ?? 0) + 1 });
      }
      return [...map.values()].sort((a, b) => a.id - b.id);
    },
  },

  actions: {
    /**
     * 모달을 엽니다.
     * @param {Object} component - 표시할 Vue 컴포넌트
     * @param {Object} props - 컴포넌트에 전달할 props
     * @param {Object} options - 추가 옵션 (e.g., { size: 'lg', closeOnEsc: false })
     */
    open(component, props = {}, options = {}) {
      // 컴포넌트는 shallowRef로 감싸 성능을 최적화합니다.
      const componentRef = shallowRef(component);
      
      this.modals.push({
        id: ++this._nextId,
        z: ++this._seq,
        min: null,   // 최소화 묶음 번호 ( 떠 있으면 null )
        pos: null,   // 끌어 옮긴 거리 ( 제자리면 null )
        component: componentRef,
        props,
        size: options.size || 'md', // 기본 사이즈는 'md'
        width: options.width || null, // 폭을 직접 ( px · 11-27 ) — 주면 size 의 폭 대신 ( 높이 · 나머지 규칙은 size 그대로 )
        // 옵션이 명시적으로 false가 아니면 모두 true로 처리
        closeOnEsc: options.closeOnEsc !== false,
        closeOnClickOutside: options.closeOnClickOutside !== false,
      });
    },

    /**
     * 모달을 닫습니다.
     * @param {Number} id - 닫을 모달의 고유 ID. 없으면 최상단 모달을 닫습니다.
     */
    close(id) {
      const targetId = id || this.active.at(-1)?.id;
      if (!targetId) return;

      // closing 상태로 변경 (트랜지션 트리거)
      const modal = this.modals.find(m => m.id === targetId);
      if (modal) modal.closing = true;

      // 트랜지션 완료 후 실제 제거
      setTimeout(() => {
        this.modals = this.modals.filter(m => m.id !== targetId);
      }, 250);
    },

    // ---- 최소화 ( 12-07 ) — 창은 그대로 살아 있고 숨기기만 한다( 입력하던 내용 유지 ) · 떠 있는 창을 한 묶음으로 ----
    minimize() {
      const group = ++this._seq;
      this.active.filter(m => !m.closing).forEach(m => { m.min = group; });
    },
    // 다시 올리기 — 떠 있는 창이 있으면 그 창들을 대신 내린다
    restore(group) {
      const list = this.modals.filter(m => m.min === group).sort((a, b) => a.z - b.z);
      if (!list.length) return;
      if (this.top) this.minimize();
      list.forEach(m => { m.min = null; m.z = ++this._seq; });
    },
    dropMinimized() {
      this.modals = this.modals.filter(m => !m.min);
    },
    // 화면을 떠나기 전 — 최소화한 창이 있으면 묻고, 떠나기로 하면 닫는다 ( true = 떠나도 됨 )
    async confirmLeave() {
      const n = this.minimized.length;
      if (!n) return true;
      const r = await showAlert('최소화한 창이 닫힙니다', `최소화한 창 ${n}개가 닫히고 저장하지 않은 내용은 사라집니다. 이동할까요?`, 'warning', 'confirm');
      if (!r.isConfirmed) return false;
      this.dropMinimized();
      return true;
    },
  },
});
