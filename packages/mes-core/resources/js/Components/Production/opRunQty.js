// 실적 등록 창의 양품 수량 기본값 ( 12-08 ) — 작업지시 품목의 「실적 기본 수량」( work_order.run_qty_mode )
//   ONE = 1개 · ALL = 남은 수량 전체 ( 기준 − 지금까지 실적 ) · 없음 = 빈칸 / 남은 수량이 없으면 빈칸
export function defaultRunQty(mode, remain) {
    const left = +Number(remain || 0).toFixed(6);
    if (left <= 0) return '';
    if (mode === 'ALL') return String(left);
    if (mode === 'ONE') return String(Math.min(1, left));
    return '';
}
