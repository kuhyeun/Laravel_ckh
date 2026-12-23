<?php

namespace MesCore\Bi\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use MesCore\Bi\Services\BiStatusService;
use MesCore\Config\Models\Partner;

/**
 * 경영분석 판매현황 ( Bi/SalesStatus ) · 구매현황 ( Bi/PurchaseStatus ) — 조회 전용 · 12-23
 *   계산 = BiStatusService ( 판매 = 출하 완료 · 구매 = 입고 완료 )
 */
class BiStatusController extends Controller {

    public function __construct(private BiStatusService $svc) {}

    public function salesData(Request $request) {
        return response()->json($this->svc->report('sales', $this->filters($request)));
    }

    public function purchaseData(Request $request) {
        return response()->json($this->svc->report('purchase', $this->filters($request)));
    }

    // 거래처 고르기 — 판매 = 고객사 · 구매 = 구매처
    public function salesForm() {
        return response()->json(['partners' => $this->partners('is_customer')]);
    }

    public function purchaseForm() {
        return response()->json(['partners' => $this->partners('is_supplier')]);
    }

    private function partners(string $flag): array {
        return Partner::where($flag, 'Y')->where('is_use', 'Y')->orderBy('partner_name')
            ->get(['partner_idx', 'partner_name'])->toArray();
    }

    private function filters(Request $request): array {
        return $request->validate([
            'from'        => 'required|date_format:Y-m-d',
            'to'          => 'required|date_format:Y-m-d|after_or_equal:from',
            'unit'        => 'nullable|in:DAY,MONTH',
            'partner_idx' => 'nullable|integer',
            'keyword'     => 'nullable|string|max:100',
            'spec'        => 'nullable|string|max:100',
            'material'    => 'nullable|string|max:100',
        ], [], ['from' => '시작일', 'to' => '종료일']);
    }
}
