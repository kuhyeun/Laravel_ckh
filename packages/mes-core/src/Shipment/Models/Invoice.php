<?php

namespace MesCore\Shipment\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;
use MesCore\Config\Models\Partner;

// 거래명세서 ( 11-30 · 저장 ) — 출하에서 자동( SHIPMENT ) · 직접 발행( MANUAL ) · 둘 다 고칠 수 있다 ( InvoiceService )
class Invoice extends Model {
    use \MesCore\Support\SerializesLocalDate;   // 날짜 JSON = KST ( 12-02 · 기본은 UTC 로 바꿔 9 시간 어긋나 보였다 )

    protected $table      = 'invoice';
    protected $primaryKey = 'invoice_idx';

    const CREATED_AT = 'create_datetime';
    const UPDATED_AT = 'update_datetime';

    public const SOURCES  = ['SHIPMENT' => '출하', 'MANUAL' => '직접'];
    public const STATUSES = ['ACTIVE' => '정상', 'CANCELED' => '취소'];
    public const VATS     = ['EXCLUDED' => '별도 10%', 'INCLUDED' => '포함', 'EXEMPT' => '면세'];

    protected $fillable = ['invoice_no', 'source', 'shipment_idx', 'partner_idx', 'trade_date', 'vat', 'receiver_address', 'receiver_tel',
                           'remark', 'supply', 'tax', 'total', 'status', 'create_account_idx', 'update_account_idx'];

    protected function casts(): array {
        return ['trade_date' => 'date:Y-m-d'];
    }

    protected static function booted(): void {
        static::creating(function (self $m) {
            if (empty($m->create_account_idx)) $m->create_account_idx = Auth::id() ?? 0;
        });
        static::updating(function (self $m) {
            $m->update_account_idx = Auth::id();
        });
    }

    public function lines(): HasMany {
        return $this->hasMany(InvoiceLine::class, 'invoice_idx', 'invoice_idx')->orderBy('line_no');
    }

    public function partner(): BelongsTo {
        return $this->belongsTo(Partner::class, 'partner_idx', 'partner_idx');
    }

    public function shipment(): BelongsTo {
        return $this->belongsTo(Shipment::class, 'shipment_idx', 'shipment_idx');
    }
}
