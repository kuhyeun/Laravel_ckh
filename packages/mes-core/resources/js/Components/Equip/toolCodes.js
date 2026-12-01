// 공구 관리 ( 11-30 ) 화면 공용 값 — 서버 ToolController::KINDS · ToolStockService 사유와 같게

// 입출고 구분 ( 이력 ) — 구매 입고는 입고관리에서 · 입고 · 출고는 공구 관리에서
export const KIND_OPTIONS = [
    { value: '',            label: '구분 전체' },
    { value: 'IN_PURCHASE', label: '구매 입고' },
    { value: 'TOOL_IN',     label: '입고' },
    { value: 'TOOL_OUT',    label: '출고' },
];
export const KIND_CLASS = {
    IN_PURCHASE: 'text-blue-700',
    TOOL_IN:     'text-blue-700',
    TOOL_OUT:    'text-red-600',
};
