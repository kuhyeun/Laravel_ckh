<?php

namespace MesCore\Purchase\Models;

use Illuminate\Database\Eloquent\Model;
use MesCore\Config\Models\Item;

// 구매요청 품목 ( 11-30 )
class PurchaseRequestLine extends Model {
    use \MesCore\Support\SerializesLocalDate;   // 날짜 JSON = KST ( 12-02 · 기본은 UTC 로 바꿔 9 시간 어긋나 보였다 )

    protected $table      = 'purchase_request_line';
    protected $primaryKey = 'purchase_request_line_idx';
    public $timestamps    = false;

    protected $fillable = ['purchase_request_idx', 'line_no', 'item_idx', 'qty', 'remark'];

    protected function casts(): array {
        return ['qty' => 'decimal:6'];
    }

    public function request() {
        return $this->belongsTo(PurchaseRequest::class, 'purchase_request_idx', 'purchase_request_idx');
    }

    public function item() {
        return $this->belongsTo(Item::class, 'item_idx', 'item_idx');
    }
}
