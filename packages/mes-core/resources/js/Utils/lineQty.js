// 품목 줄 수량 검사 ( 11-30 ) — 저장 전에 화면에서 바로 막는다 ( 서버에 보내지 않음 )
//   수주 · 구매 · 거래명세서가 같이 쓴다 — 수량이 비었거나 0 이하인 줄
//   돌려주는 값 = { 'lines.{n}.qty': ['…'] } ( 서버 422 오류와 같은 모양 — 줄의 수량 칸 아래에 그대로 보인다 ) · 없으면 {}
export function qtyErrors(lines, key = 'qty') {
    const errs = {};
    (lines ?? []).forEach((l, i) => {
        const v = l?.[key];
        const n = Number(v);
        if (v === '' || v === null || v === undefined || isNaN(n)) errs[`lines.${i}.${key}`] = ['수량을 넣으세요.'];
        else if (!(n > 0)) errs[`lines.${i}.${key}`] = ['수량은 0보다 커야 합니다.'];
    });
    return errs;
}
