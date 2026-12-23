import { defineStore } from 'pinia';
import { shallowRef } from 'vue';
import { showAlert } from '@core/Utils/message';

// 막대 탭의 「A › B」 용 짧은 이름 ( 12-14 ) — 「외주 출고 / 입고 [ WO-… · 공정 ]」 → 「외주 출고 / 입고」 ( 번호 · 괄호 · 「— …」 뺌 )
export const shortTitle = (t) => {
  // 첫 「[」부터 끝까지 뺀다 — 품목 표시 안에 [ 규격 ] 이 또 있으면 「 ]」가 남았다 ( 12-14 )
  const s = String(t || '창').replace(/\s*\[.*$/, '').replace(/\s*\([^)]*\)\s*$/, '').replace(/\s+—.*$/, '').trim();
  return s || String(t || '창');
};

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
    // 최소화한 창 ( 12-07 · 12-14 창 하나씩 ) — 막대 탭 하나 = 창 하나 · label = 「연 창 › 이 창」( 짧은 이름 ) · title = 전체 제목( 마우스 설명 )
    minimized(state) {
      const map = new Map();
      for (const m of state.modals.filter(m => m.min && !m.closing).sort((a, b) => a.z - b.z)) {
        const parent = state.modals.find(x => x.id === m.parent && !x.closing);
        const title = m.props?.modalTitle || '창';
        map.set(m.min, {
          id: m.min, title,
          // 탭 글자 : 부모가 있으면 「공정 실적 › 외주 출고 / 입고」( 짧은 이름 ) · 없으면 제목 그대로
          label: parent ? `${shortTitle(parent.props?.modalTitle)} › ${shortTitle(title)}` : title,
          count: (map.get(m.min)?.count ?? 0) + 1,
        });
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
        parent: this.top?.id ?? null,   // 연 창 ( 12-14 — 열 때 맨 위 창 · 화면에서 열면 null ) — 최소화한 자식은 부모를 닫을 때 같이 닫는다
        pos: null,   // 끌어 옮긴 거리 ( 제자리면 null )
        component: componentRef,
        props,
        size: options.size || 'md', // 기본 사이즈는 'md'
        width: options.width || null, // 폭을 직접 ( px · 11-27 ) — 주면 size 의 폭 대신 ( 높이 · 나머지 규칙은 size 그대로 )
        // 옵션이 명시적으로 false가 아니면 모두 true로 처리
        closeOnEsc: options.closeOnEsc !== false,
        closeOnClickOutside: options.closeOnClickOutside !== false,
        beforeClose: options.beforeClose,
      });
    },

    /**
     * 모달을 닫습니다.
     * @param {Number} id - 닫을 모달의 고유 ID. 없으면 최상단 모달을 닫습니다.
     */
    close(id) {
      const targetId = id || this.active.at(-1)?.id;
      if (!targetId) return;
      if (this.modals.find(m => m.id === targetId)?.beforeClose?.() === false) return;

      // 최소화해 둔 자식 · 손자 창도 같이 닫는다 ( 12-14 — 떠 있는 자식은 그대로 : 창을 열고 자기를 닫는 흐름 )
      const ids = [targetId];
      for (let i = 0; i < ids.length; i++) {
        this.modals.filter(m => m.parent === ids[i] && m.min && !m.closing).forEach(m => ids.push(m.id));
      }

      // closing 상태로 변경 (트랜지션 트리거)
      this.modals.filter(m => ids.includes(m.id)).forEach(m => { m.closing = true; });

      // 트랜지션 완료 후 실제 제거
      setTimeout(() => {
        this.modals = this.modals.filter(m => !ids.includes(m.id));
      }, 250);
    },

    // ---- 최소화 ( 12-07 ) — 창은 그대로 살아 있고 숨기기만 한다( 입력하던 내용 유지 ) ----
    //   12-14 : 누른 창 하나만 ( 기본 = 맨 위 창 ) — 부모 창은 그대로 떠 있다
    minimize(id = null) {
      const m = id ? this.modals.find(x => x.id === id) : this.top;
      if (!m || m.min || m.closing) return;
      m.min = ++this._seq;
    },
    // 다시 올리기 계획 ( 12-14 ) — raise = 최소화된 조상( 부모 · 조부모 … ) + 그 창 ( 아래→위 ) · lower = 떠 있는 창 중 조상이 아닌 것( 대신 내린다 )
    restorePlan(group) {
      const list = this.modals.filter(m => m.min === group && !m.closing);
      if (!list.length) return { raise: [], lower: [] };
      const chain = [];   // 조상 ( 가까운 것부터 )
      for (let p = this.modals.find(x => x.id === list[0].parent); p && !p.closing; p = this.modals.find(x => x.id === p.parent)) chain.push(p);
      const ancestorIds = new Set(chain.map(m => m.id));
      const raise = [...chain.filter(m => m.min).sort((a, b) => a.z - b.z), ...list.sort((a, b) => a.z - b.z)];
      const lower = this.active.filter(m => !m.closing && !ancestorIds.has(m.id));
      return { raise, lower };
    },
    // 다시 올리기 — 조상이 최소화돼 있으면 같이 올리고, 관계없는 떠 있는 창은 대신 내린다 ( 창마다 탭 )
    restore(group) {
      const { raise, lower } = this.restorePlan(group);
      if (!raise.length) return;
      lower.forEach(m => this.minimize(m.id));
      this.raise(raise);
    },
    raise(list) {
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
