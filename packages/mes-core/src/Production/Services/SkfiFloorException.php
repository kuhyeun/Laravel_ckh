<?php

namespace MesCore\Production\Services;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

// SKFI의 응답 본문과 HTTP 예외(주소·키·도면)는 그대로 전송하거나 기록하지 않는다.
final class SkfiFloorException extends RuntimeException implements ShouldntReport
{
    public function __construct(int $status, string $message, private string $reason = 'skfi_floor')
    {
        parent::__construct($message, $status);
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'code' => $this->reason], $this->getCode())
            ->header('Cache-Control', 'private, no-store');
    }
}
