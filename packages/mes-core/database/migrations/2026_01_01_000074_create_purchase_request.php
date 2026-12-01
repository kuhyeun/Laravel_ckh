<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 구매요청 ( 11-30 · 공구 관리 3단계 ) — 공구 관리에서 요청 → 구매관리 「공구 요청」 탭에서 골라 발주
//   purchase_request            : 요청 한 건 ( 요청번호 PR-YYMMDD-NNN ) — 공구 전용이 아니다( request_type · 나중에 자재 요청도 )
//   purchase_request_line       : 요청 품목 ( 공구 여러 개 )
//   purchase_order_line_request : 발주 품목 ↔ 요청 품목 ( 몫 수량 — 수주 자재 출처 purchase_order_line_source 와 같은 모양 )
//   상태는 발주 · 입고에 따라 다시 계산 ( PurchaseRequestService::refresh ) — 반려 · 취소 · 완료 처리만 사람이 정한다
//     REQUESTED 요청 · PARTIAL 일부 발주 · ORDERED 발주 완료 · RECEIVED 입고 완료 · REJECTED 반려 · CANCELED 취소 · CLOSED 완료 처리
return new class extends Migration {

    public function up(): void {
        if (!Schema::hasTable('purchase_request')) {
            Schema::create('purchase_request', function (Blueprint $table) {
                $table->id('purchase_request_idx')->comment('구매요청 IDX');
                $table->string('request_no', 30)->comment('요청번호 ( PR-YYMMDD-NNN )');
                $table->string('request_type', 20)->default('TOOL')->comment('요청 종류 ( TOOL 공구 )');
                $table->date('request_date')->comment('요청일');
                $table->date('need_date')->nullable()->comment('필요일');
                $table->string('reason', 200)->nullable()->comment('요청 사유');
                $table->enum('status', ['REQUESTED', 'PARTIAL', 'ORDERED', 'RECEIVED', 'REJECTED', 'CANCELED', 'CLOSED'])->default('REQUESTED')
                    ->comment('상태 ( 요청 · 일부 발주 · 발주 완료 · 입고 완료 · 반려 · 취소 · 완료 처리 )');
                $table->string('reject_reason', 200)->nullable()->comment('반려 사유');
                $table->integer('handled_account_idx')->nullable()->comment('반려 · 완료 처리한 사람');
                $table->dateTime('handled_at')->nullable()->comment('반려 · 완료 처리한 때');
                $table->integer('request_account_idx')->comment('요청자');
                $table->integer('create_account_idx')->comment('등록자');
                $table->timestamp('create_datetime')->useCurrent()->comment('등록일');
                $table->integer('update_account_idx')->nullable()->comment('수정자');
                $table->timestamp('update_datetime')->nullable()->useCurrentOnUpdate()->comment('수정일');

                $table->unique('request_no');
                $table->index(['request_type', 'status']);
                $table->index('request_date');
                $table->comment('구매요청');
            });
        }

        if (!Schema::hasTable('purchase_request_line')) {
            Schema::create('purchase_request_line', function (Blueprint $table) {
                $table->id('purchase_request_line_idx')->comment('구매요청 품목 IDX');
                $table->unsignedBigInteger('purchase_request_idx')->comment('구매요청');
                $table->unsignedSmallInteger('line_no')->default(0)->comment('표시 순서');
                $table->foreignId('item_idx')->comment('품목')->constrained(table: 'item', column: 'item_idx')->restrictOnDelete();
                $table->decimal('qty', 18, 6)->comment('요청 수량');
                $table->string('remark', 200)->nullable()->comment('비고');

                $table->index(['purchase_request_idx', 'line_no']);
                $table->foreign('purchase_request_idx')->references('purchase_request_idx')->on('purchase_request')->cascadeOnDelete();
                $table->comment('구매요청 품목');
            });
        }

        if (!Schema::hasTable('purchase_order_line_request')) {
            Schema::create('purchase_order_line_request', function (Blueprint $table) {
                $table->id('purchase_order_line_request_idx')->comment('IDX');
                $table->unsignedBigInteger('purchase_order_line_idx')->comment('발주 품목');
                $table->unsignedBigInteger('purchase_request_line_idx')->comment('구매요청 품목');
                $table->decimal('qty', 18, 6)->comment('이 요청 몫 수량');
                $table->integer('create_account_idx')->comment('등록자');
                $table->timestamp('create_datetime')->useCurrent()->comment('등록일');

                $table->unique(['purchase_order_line_idx', 'purchase_request_line_idx'], 'uk_po_line_request');
                $table->index('purchase_request_line_idx');
                $table->foreign('purchase_order_line_idx')->references('purchase_order_line_idx')->on('purchase_order_line')->cascadeOnDelete();
                $table->foreign('purchase_request_line_idx')->references('purchase_request_line_idx')->on('purchase_request_line')->cascadeOnDelete();
                $table->comment('발주 품목 출처 ( 구매요청 )');
            });
        }
    }

    public function down(): void {
        Schema::dropIfExists('purchase_order_line_request');
        Schema::dropIfExists('purchase_request_line');
        Schema::dropIfExists('purchase_request');
    }
};
