<?php

namespace MesCore\Quality\Services;

use Carbon\Carbon;
use Illuminate\Validation\ValidationException;
use MesCore\Quality\Models\Inspection;
use MesCore\Support\DateEdit;

/**
 * 검사 시작일시 · 종료일시 공통 ( 12-17 ) — 수입 · 공정( 회차 · 초중종 ) · 출하 · 외주 검사가 같이 쓴다
 *   - 검사일시( inspected_at ) = 재고 · 불량에 잡히는 시각 / 시작 · 종료 = 실제로 검사한 시간 ( 재고에 영향 없음 )
 *   - 저장 : 컨트롤러 validate 에 rules() · messages() · LABELS → 서비스 Inspection::create 에 values()
 *   - 화면 : out() · Components/Quality/InspectionTimeFields.vue( 입력 ) · InspectionTimeText.vue( 결과 · 수정 )
 *   - 합계 : workedMinutes() — 같은 사람의 겹친 시간은 한 번만 ( 검사불량이력 · 검사자별 합계 )
 */
class InspectionTime {

    public const LABELS = ['started_at' => '검사 시작일시', 'ended_at' => '검사 종료일시'];

    public static function rules(): array {
        return [
            'started_at' => 'required|date_format:Y-m-d\TH:i',
            'ended_at'   => 'required|date_format:Y-m-d\TH:i|after_or_equal:started_at',
        ];
    }

    public static function messages(): array {
        return [
            'started_at.required'     => '시작한 일시를 넣으세요.',
            'ended_at.required'       => '끝난 일시를 넣으세요.',
            'ended_at.after_or_equal' => '검사 종료일시가 시작일시보다 빠릅니다.',
        ];
    }

    public static function values(array $data): array {
        return [
            'started_at' => !empty($data['started_at']) ? Carbon::parse($data['started_at']) : null,
            'ended_at'   => !empty($data['ended_at']) ? Carbon::parse($data['ended_at']) : null,
        ];
    }

    public static function out(Inspection $i): array {
        return [
            'started_at' => $i->started_at?->format('Y-m-d H:i'),
            'ended_at'   => $i->ended_at?->format('Y-m-d H:i'),
        ];
    }

    // 시작 · 종료만 고친다 ( 판정 · 수량 · 검사일시 · 재고는 그대로 )
    public static function edit(Inspection $i, mixed $start, mixed $end): void {
        if ($i->is_canceled === 'Y') {
            throw ValidationException::withMessages(['inspection' => ['취소된 검사는 고칠 수 없습니다.']]);
        }
        $s = DateEdit::dateTime($start, 'started_at', self::LABELS['started_at']);
        $e = DateEdit::dateTime($end, 'ended_at', self::LABELS['ended_at']);
        DateEdit::order($s, $e, 'ended_at', self::messages()['ended_at.after_or_equal']);
        DateEdit::remember(['inspection_idx' => $i->inspection_idx] + self::out($i));
        $i->fill(['started_at' => $s, 'ended_at' => $e])->save();
    }

    /**
     * 한 사람이 검사한 시간( 분 ) — 겹친 구간은 한 번만 센다 ( 여러 품목을 같은 시간에 검사했으면 그 시간은 한 번 )
     * @param array<array{0:int,1:int}> $spans [ 시작, 종료 ] 초
     */
    public static function workedMinutes(array $spans): int {
        sort($spans);
        $sum = 0;
        $until = null;
        foreach ($spans as [$s, $e]) {
            if ($until !== null && $s < $until) $s = $until;
            if ($e > $s) $sum += $e - $s;
            $until = max($until ?? $e, $e);
        }
        return intdiv($sum, 60);
    }
}
