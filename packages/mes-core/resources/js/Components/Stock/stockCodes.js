// 수불 전표 · 입고 줄 상태 · 입고검사 방식 ( 서버 StockTxn · StockTxnLine 상수와 맞출 것 )
import { STATUS_COLOR } from '@core/Utils/colors';

export const RECEIPT_STATUSES = [
    { value: 'WAIT',     label: '검사대기', color: STATUS_COLOR.attention },
    { value: 'DONE',     label: '입고완료', color: STATUS_COLOR.done },
    { value: 'CANCELED', label: '취소',     color: STATUS_COLOR.off },
];

export const INSP_MODES = [
    // 입고검사 = 한다 / 안 한다 ( 11-13 — 샘플링 · 전수 구분을 없앴다 )
    { value: 'NONE', label: '무검사' },
    { value: 'FULL', label: '검사' },
];

export const INSP_RESULTS = { PASS: '합격', FAIL: '불합격', PARTIAL: '부분 합격' };

export const receiptStatusLabel = (v) => RECEIPT_STATUSES.find(s => s.value === v)?.label ?? v ?? '';
export const receiptStatusColor = (v) => RECEIPT_STATUSES.find(s => s.value === v)?.color ?? STATUS_COLOR.idle;
export const inspModeLabel      = (v) => INSP_MODES.find(s => s.value === v)?.label ?? v ?? '';

// 수량 표시 — 수량 + 단위 ( 원소재의 '규격 × 개수' 표시는 없앰 · 11-12 — 부르는 쪽이 넘기는 셋째 값은 쓰지 않는다 )
export function qtyText(qty, unit) {
    const n = Number(qty ?? 0).toLocaleString(undefined, { maximumFractionDigits: 6 });
    return `${n} ${unit ?? ''}`.trim();
}

// 재고 화면 범위별 API ( 자재관리 /stock · 제품관리 /product — 서버 routes/stock.php · product.php )
//   같은 화면 · 창을 자재 · 제품이 같이 쓴다 — 권한( 메뉴 )과 품목 구분은 서버 라우트가 정한다
//   창고이동은 하나( stock.move.save · saveMany — 11-27 창고이동 메뉴 · 이력 · 취소 없앰 )
export const STOCK_ROUTES = {
    material: {
        list: 'stock.list', history: 'stock.history', warehouses: 'stock.warehouses',
        adjustList: 'stock.adjust.list', adjustReasons: 'stock.adjust.reasons', adjustSave: 'stock.adjust.save', adjustCancel: 'stock.adjust.cancel', adjustEditDate: 'stock.adjust.editDate',
        adjustItemLots: 'stock.adjust.itemLots', adjustLotChange: 'stock.adjust.lotChange',   // 재고조정 창 ( 11-25 )
        miscList: 'stock.misc.list', miscItemLots: 'stock.misc.itemLots', miscWorkOrders: 'stock.misc.workOrders', miscSave: 'stock.misc.save', miscSaveMany: 'stock.misc.saveMany', miscCancel: 'stock.misc.cancel', miscEditDate: 'stock.misc.editDate',
    },
    product: {
        list: 'product.stock.list', history: 'product.stock.history', warehouses: 'product.stock.warehouses',
        adjustList: 'product.adjust.list', adjustReasons: 'product.adjust.reasons', adjustSave: 'product.adjust.save', adjustCancel: 'product.adjust.cancel', adjustEditDate: 'product.adjust.editDate',
        adjustItemLots: 'product.adjust.itemLots', adjustLotChange: 'product.adjust.lotChange',
        miscList: 'product.issue.misc.list', miscItemLots: 'product.issue.misc.itemLots', miscWorkOrders: 'product.issue.misc.workOrders', miscSave: 'product.issue.misc.save', miscSaveMany: 'product.issue.misc.saveMany', miscCancel: 'product.issue.misc.cancel', miscEditDate: 'product.issue.misc.editDate',
        productionList: 'product.receipt.list', shipmentList: 'product.issue.shipments',
    },
};
