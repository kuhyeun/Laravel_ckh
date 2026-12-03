<?php

namespace MesCore\Config\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;

// BOM ( BAS-03 ) — 품목 × 버전. 변경 한 번이 버전 하나이므로 버전 목록이 곧 변경 이력
//   owner_type : ITEM 품목 BOM( BOM관리 · scopeItemBoms ) / ORDER_LINE 수주 줄 자재( 수주 저장 때 품목 BOM 복사 · 목록에 안 보임 )
class Bom extends Model {
    use \MesCore\Support\SerializesLocalDate;   // 날짜 JSON = KST ( 12-02 · 기본은 UTC 로 바꿔 9 시간 어긋나 보였다 )

    const OWNER_ITEM       = 'ITEM';
    const OWNER_ORDER_LINE = 'ORDER_LINE';

    protected $table      = 'bom';
    protected $primaryKey = 'bom_idx';
    public $incrementing  = true;

    const CREATED_AT = 'create_datetime';
    const UPDATED_AT = 'update_datetime';

    protected $fillable = [
        'owner_type',
        'sales_order_line_idx',
        'base_bom_idx',
        'item_idx',
        'version',
        'is_active',
        'activated_at',
        'changed_at',
        'approved_at',
        'approved_by',
        'remark',
        'create_account_idx',
        'update_account_idx',
    ];

    protected $attributes = [
        'owner_type' => self::OWNER_ITEM,
        'is_active'  => 'N',
    ];

    // 품목 BOM 만 ( 수주 줄 자재는 BOM관리 · 활성 BOM 찾기 · 순환 검사에 나오지 않는다 )
    public function scopeItemBoms(Builder $query): Builder {
        return $query->where('bom.owner_type', self::OWNER_ITEM);
    }

    protected function casts(): array {
        return [
            'activated_at' => 'datetime',
            'approved_at'  => 'datetime',
            'changed_at'   => 'date',
        ];
    }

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

    public function lines(): HasMany {
        return $this->hasMany(BomLine::class, 'bom_idx', 'bom_idx')->orderBy('seq')->orderBy('bom_line_idx');
    }

    // 승인은 관문이 아니라 기록이다 ( 승인 없이도 활성 전환은 된다 — 경고만 )
    public function isApproved(): bool {
        return $this->approved_at !== null;
    }

    // 승인 사용 ( 정책 bom.approval · 11-25 · 기본 끔 ) — 끄면 승인 해제도 없다 ( 저장한 버전이 바로 활성 )
    // 다음 버전 이름 ( 12-03 · 버전을 비우고 저장 · [버전 추가] ) — 그 품목 BOM 의 「V + 숫자」 중 가장 큰 수 + 1 · 없으면 V1
    //   V 숫자가 아닌 이름( 예 : 2024A )만 있으면 그 개수 + 1 부터 · 이미 있는 이름이면 다음 수로
    public static function nextVersion(int $itemIdx): string {
        $names = self::itemBoms()->where('item_idx', $itemIdx)->pluck('version')->map(fn ($v) => strtoupper(trim((string) $v)))->all();
        $max = 0;
        foreach ($names as $v) {
            if (preg_match('/^V(\d+)$/', $v, $m)) $max = max($max, (int) $m[1]);
        }
        $n = $max > 0 ? $max + 1 : count($names) + 1;
        while (in_array('V' . $n, $names, true)) $n++;
        return 'V' . $n;
    }

    public static function approvalOn(): bool {
        return app(\MesCore\Basic\Services\PolicyService::class)->isEnabled('bom.approval');
    }

    // 승인 후 라인을 고치면 승인이 풀린다 ( 승인한 내용과 다른 것이 되므로 ) — 승인을 쓰지 않으면 그대로
    public function clearApproval(): void {
        if (!self::approvalOn()) {
            return;
        }
        $this->approved_at = null;
        $this->approved_by = null;
    }
}
