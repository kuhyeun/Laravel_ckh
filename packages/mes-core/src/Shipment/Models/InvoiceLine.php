<?php

namespace MesCore\Shipment\Models;

use Illuminate\Database\Eloquent\Model;

// 거래명세서 줄 ( 11-30 ) — 품번 · 품명 · 규격 · 단위는 그때 값 ( 품목을 고쳐도 그대로 )
class InvoiceLine extends Model {
    use \MesCore\Support\SerializesLocalDate;   // 날짜 JSON = KST ( 12-02 · 기본은 UTC 로 바꿔 9 시간 어긋나 보였다 )

    protected $table      = 'invoice_line';
    protected $primaryKey = 'invoice_line_idx';
    public $timestamps    = false;

    protected $fillable = ['invoice_idx', 'line_no', 'item_idx', 'sales_order_line_idx', 'item_code', 'item_name', 'item_spec', 'unit', 'qty', 'unit_price', 'supply', 'tax', 'remark'];
}
