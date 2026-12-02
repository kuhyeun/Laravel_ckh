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
            header: s.header || c.header,
            hidden,
            _userHidden: hidden,
            _savedWidth: s.width ?? null,
            // 저장한 너비 : 고정 열 = width / 남는 폭을 채우는 열( 코드에 width 없음 · minWidth ) = 최소 너비 ( 12-02 — 고정하면 다른 열을 줄였을 때 오른쪽이 비었다 )
            ...(s.width ? (isFlex(c) ? { minWidth: s.width } : { width: s.width }) : {}),
        });
    }
    for (const c of byName.values()) ordered.push({ ...c, _origHeader: c.header, _origWidth: c.width ?? null, _userHidden: false, _savedWidth: null });

    return [...ordered, ...fixed];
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
