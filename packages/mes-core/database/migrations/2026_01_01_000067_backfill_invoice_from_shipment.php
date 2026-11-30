<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use MesCore\Shipment\Models\Shipment;
use MesCore\Shipment\Services\InvoiceService;

// 거래명세서 옮기기 ( 11-30 ) — 지금까지 출하 완료 건마다 그려 주던 명세서를 저장한다 ( 목록이 전과 같게 )
//   출하 완료( DONE ) 건만 · 이미 있으면 건너뜀 · 출하일 순서로 번호( IV-YYMMDD-NNN )
return new class extends Migration {

    public function up(): void {
        $svc   = app(InvoiceService::class);
        $ships = Shipment::with(['partner', 'lines.item', 'lines.salesOrderLine.order'])->where('status', 'DONE')
            ->whereNotIn('shipment_idx', DB::table('invoice')->whereNotNull('shipment_idx')->select('shipment_idx'))
            ->orderBy('shipped_at')->orderBy('shipment_idx')->get();
        $sites = $svc->firstSites($ships->pluck('partner_idx')->all());
        DB::transaction(function () use ($ships, $svc, $sites) {
            foreach ($ships as $s) $svc->createFromShipment($s, $sites);
        });
    }

    public function down(): void {
        DB::table('invoice')->where('source', 'SHIPMENT')->delete();
    }
};
