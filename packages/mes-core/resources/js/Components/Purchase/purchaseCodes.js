// 발주 상태 · 줄 상태 ( 서버 PurchaseOrder::STATUSES · PurchaseOrderLine::LINE_STATUSES 와 맞출 것 )
//   머리 상태는 수주와 같다 — orderCodes 를 그대로 쓴다
export { ORDER_STATUSES, EDITABLE_STATUSES, orderStatusLabel, orderStatusColor, STATUS_FILTER_OPTIONS, APPROVAL_MARKS, approvalMarkHtml } from '@core/Components/Order/orderCodes';

export const LINE_STATUSES = [
    { value: 'OPEN',     label: '진행' },
    { value: 'DONE',     label: '입고 완료' },
    { value: 'CANCELED', label: '취소' },
];

export const lineStatusLabel = (v) => LINE_STATUSES.find(s => s.value === v)?.label ?? v ?? '';

// 품목 대분류 표시 ( 발주는 자재가 기본, 제품은 경고 후 허용 )
export const itemGroupLabel = (type) => type === 'PRODUCT' ? '제품' : '자재';

// 구매요청 상태 ( 11-30 · 서버 PurchaseRequest::STATUSES ) — 공구 관리 「구매요청 내역」 · 구매관리 「공구 요청」
export const REQUEST_STATUSES = [
    { value: 'REQUESTED', label: '요청',      color: '#b45309' },
    { value: 'PARTIAL',   label: '일부 발주', color: '#c2410c' },
    { value: 'ORDERED',   label: '발주 완료', color: '#1d4ed8' },
    { value: 'RECEIVED',  label: '입고 완료', color: '#15803d' },
    { value: 'REJECTED',  label: '반려',      color: '#dc2626' },
    { value: 'CANCELED',  label: '취소',      color: '#9ca3af' },
    { value: 'CLOSED',    label: '완료 처리', color: '#6b7280' },
];
export const requestStatusLabel = (v) => REQUEST_STATUSES.find(s => s.value === v)?.label ?? v ?? '';
export const requestStatusColor = (v) => REQUEST_STATUSES.find(s => s.value === v)?.color ?? '#6b7280';
// 구매관리 탭 거르기 — 기본 「발주 대기」( 요청 · 일부 발주 )
export const REQUEST_STATUS_FILTER = [
    { value: 'OPEN', label: '발주 대기' },
    { value: '',     label: '상태 전체' },
    ...REQUEST_STATUSES.map(s => ({ value: s.value, label: s.label })),
];
