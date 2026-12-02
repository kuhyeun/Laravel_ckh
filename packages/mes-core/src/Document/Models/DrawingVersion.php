<?php

namespace MesCore\Document\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;
use MesCore\Config\Models\Item;

// 도면 버전 ( 11-27 · 11001 도면 버전 관리 ) — 품목마다 여러 버전 · 파일은 attachment( ref_type = drawing_version )
class DrawingVersion extends Model {
    use \MesCore\Support\SerializesLocalDate;   // 날짜 JSON = KST ( 12-02 · 기본은 UTC 로 바꿔 9 시간 어긋나 보였다 )

    // 첨부 대상 이름 ( AttachmentService 등록 · attachment.ref_type )
    public const REF_TYPE = 'drawing_version';

    protected $table      = 'drawing_version';
    protected $primaryKey = 'drawing_version_idx';
    public $incrementing  = true;

    const CREATED_AT = 'create_datetime';
    const UPDATED_AT = 'update_datetime';

    protected $fillable = ['item_idx', 'version_no', 'remark', 'create_account_idx', 'update_account_idx'];

    protected static function booted(): void {
        static::creating(function (self $m) {
            if (empty($m->create_account_idx)) {
                $m->create_account_idx = Auth::id() ?? 0;
            }
        });
        static::updating(function (self $m) {
            $m->update_account_idx = Auth::id();
        });
    }

    public function item(): BelongsTo {
        return $this->belongsTo(Item::class, 'item_idx', 'item_idx');
    }

    // 자동 번호 : 그 품목의 V+숫자 중 가장 큰 수 + 1 ( 없으면 V1 )
    public static function nextNo(int $itemIdx): string {
        $max = 0;
        foreach (self::where('item_idx', $itemIdx)->pluck('version_no') as $no) {
            if (preg_match('/^V(\d+)$/i', trim($no), $m)) $max = max($max, (int) $m[1]);
        }
        return 'V' . ($max + 1);
    }
}
