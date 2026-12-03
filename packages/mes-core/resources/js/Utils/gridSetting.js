// 그리드 열 설정 ( DataGrid setting-key ) — 사용자별 표시 · 이름 · 순서 · 너비
//   저장 형태 : [{ name, header?, hidden?, width? }] — 순서가 곧 열 순서
//   설정 대상 = 이름이 있고 '_' 로 시작하지 않고 화면 코드가 숨긴( hidden: true ) 열이 아닌 것
//   화면 코드에 lockHide: true 를 준 열은 숨길 수 없다 ( 이름 · 순서는 바꿀 수 있다 )
//   저장에 없는 열( 새로 생긴 열 )은 끝에 보이게 붙고, 저장에만 있는 열( 없어진 열 )은 무시한다

export const isSettable = (c) => !!c.name && !c.name.startsWith('_') && c.name !== 'mesDetail' && !c.hidden;
// 남는 폭을 채우는 열 — 화면 코드에 width 가 없는 열( minWidth 만 · 아무것도 없음 ) ( 12-02 )
export const isFlex = (c) => (c._origWidth !== undefined ? c._origWidth : c.width) == null;

/**
 * 화면 열 + 저장 설정 → 그리드에 줄 열
 *   사용자가 숨긴 열은 hidden: true + _userHidden ( 엑셀에는 나가고 숨김 처리 )
 *   _origHeader = 화면 코드의 원래 이름 ( 설정 창 · 기본값으로 ) / _origWidth = 화면 코드의 너비 ( 없으면 자동 )
 */
export function applyGridSetting(base, saved) {
    const settable = base.filter(isSettable);
    const fixed    = base.filter(c => !isSettable(c));   // 코드가 숨긴 열 등 — 그대로 뒤에
    const byName   = new Map(settable.map(c => [c.name, c]));
    const ordered  = [];

    for (const s of saved ?? []) {
        const c = byName.get(s.name);
        if (!c) continue;
        byName.delete(s.name);
        const hidden = !!s.hidden && !c.lockHide;
        ordered.push({
            ...c,
            _origHeader: c.header,
            _origWidth: c.width ?? null,
            _origMinWidth: c.minWidth ?? null,
            header: s.header || c.header,
            hidden,
            _userHidden: hidden,
            _savedWidth: s.width ?? null,
        });
    }
    for (const c of byName.values()) ordered.push({ ...c, _origHeader: c.header, _origWidth: c.width ?? null, _origMinWidth: c.minWidth ?? null, _userHidden: false, _savedWidth: null });

    return [...fitFlex(ordered), ...fixed];
}

/**
 * 저장한 너비 입히기 ( 12-03 — 끈 너비 그대로 · 코드 minWidth 까지만 줄어든다 )
 *   고정 열 : width = 저장 너비 ( 코드 minWidth 밑으로는 안 줄인다 )
 *   남는 폭을 채우는 열( 코드에 width 없음 ) : 저장 너비가 있으면 그 너비로 고정 — 남는 폭은 저장 너비가 없는 채우는 열들이 나눈다
 *     채우는 열이 하나도 안 남으면( 다 끌었다 ) 보이는 마지막 열이 그 너비를 「최소 너비」로 두고 남는 폭을 받는다 ( 오른쪽이 비지 않게 )
 *     — 방금 끈 열( keepName )이면 그 앞 열
 *   ( 12-02 에는 채우는 열의 저장 너비를 최소 너비로만 썼다 → 채우는 열끼리 남는 폭을 똑같이 나눠 줄인 열이 다시 늘어났다 )
 */
export function fitFlex(cols, keepName = null) {
    const out = cols.map(c => {
        const o = { ...c };
        const origMin = o._origMinWidth !== undefined ? o._origMinWidth : o.minWidth;
        const w = o._savedWidth;
        if (o._origHeader === undefined) return o;   // 설정 대상 아님
        if (!w) {
            if (isFlex(o)) delete o.width; else o.width = o._origWidth;   // 앞서 남는 폭을 받던 열이면 코드 너비로 되돌린다
            if (origMin) o.minWidth = origMin; else delete o.minWidth;
            return o;
        }
        o.width = origMin ? Math.max(w, origMin) : w;   // minWidth 밑으로는 안 줄인다 ( 12-03 )
        if (origMin) o.minWidth = origMin; else delete o.minWidth;
        return o;
    });
    const shown = out.filter(c => c._origHeader !== undefined && !c.hidden);
    const flex = shown.filter(isFlex);
    if (flex.length && !flex.some(c => !c._savedWidth)) {
        // 채우는 열이 다 끈 너비로 고정되면 보이는 마지막 열이 남는 폭을 받는다 ( 방금 끈 열이면 그 앞 열 )
        //   ( 12-03 · 전에는 채우는 열 중에서 골라 — 채우는 열이 하나뿐인 화면은 그 열이 다시 채워 줄여도 원복됐다 · 작업지시관리 품목 )
        const filler = [...shown].reverse().find(c => c.name !== keepName) ?? flex[flex.length - 1];
        filler.minWidth = filler.width ?? filler._savedWidth;
        delete filler.width;
    }
    return out;
}

// 그리드 열 → 저장 형태 ( 설정 대상만, 현재 순서 )
export function toSetting(columns) {
    return columns.filter(c => c._origHeader !== undefined).map(c => ({
        name:   c.name,
        header: c.header !== c._origHeader ? c.header : null,
        hidden: !!c._userHidden,
        width:  c._savedWidth ?? null,   // 사용자가 끌거나 설정 창에 넣은 너비만
    }));
}
