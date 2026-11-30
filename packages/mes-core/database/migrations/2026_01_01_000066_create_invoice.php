<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 거래명세서 저장 ( 11-30 ) — 전에는 출하 완료 건을 그때그때 그렸다( 저장 없음 ) → 명세서를 저장해 직접 발행 · 수정
//   source : SHIPMENT( 출하 처리 때 자동 · shipment_idx ) · MANUAL( [+ 명세서 발행] — 수주 품목을 가져와도 수주 연결은 남기지 않는다 )
//   만든 뒤에는 출하와 따로 ( 명세서를 고쳐도 출하 · 재고는 그대로 ) · 출하를 취소하면 그 명세서는 CANCELED
//   줄은 그 시점의 품번 · 품명 · 규격 · 단위를 저장 ( 품목을 고쳐도 발행한 명세서는 그대로 )
//   받는 쪽 주소 · 전화도 저장 ( 출하 주소 → 출고지 → 거래처 ) — 명세서에서 고칠 수 있다
//   기존 출하 완료 건은 000067 이 명세서로 옮긴다
return new class extends Migration {

    public function up(): void {
        if (!Schema::hasTable('invoice')) {
            Schema::create('invoice', function (Blueprint $table) {
                $table->id('invoice_idx')->comment('거래명세서 IDX');
                $table->string('invoice_no', 30)->unique()->comment('명세서 번호 ( IV-YYMMDD-NNN · 거래일자 기준 )');
                $table->enum('source', ['SHIPMENT', 'MANUAL'])->comment('구분 ( 출하 자동 · 직접 발행 )');
                $table->unsignedBigInteger('shipment_idx')->nullable()->unique()->comment('출하 ( 출하에서 만든 명세서 )');
                $table->foreignId('partner_idx')->comment('고객사')->constrained(table: 'partner', column: 'partner_idx')->restrictOnDelete();
                $table->date('trade_date')->comment('거래일자');
                $table->enum('vat', ['EXCLUDED', 'INCLUDED', 'EXEMPT'])->comment('과세 ( 별도 · 포함 · 면세 — 기본 = 정책 invoice.vat )');
                $table->string('receiver_address', 200)->nullable()->comment('받는 쪽 주소');
                $table->string('receiver_tel', 50)->nullable()->comment('받는 쪽 전화');
                $table->text('remark')->nullable()->comment('비고');
                $table->decimal('supply', 18, 2)->default(0)->comment('공급가액 합');
                $table->decimal('tax', 18, 2)->default(0)->comment('세액 합');
                $table->decimal('total', 18, 2)->default(0)->comment('합계');
                $table->enum('status', ['ACTIVE', 'CANCELED'])->default('ACTIVE')->comment('상태 ( 출하를 취소하면 CANCELED )');
                $table->integer('create_account_idx')->comment('등록자');
                $table->timestamp('create_datetime')->useCurrent()->comment('등록일');
                $table->integer('update_account_idx')->nullable()->comment('수정자');
                $table->timestamp('update_datetime')->nullable()->useCurrentOnUpdate()->comment('수정일');
                $table->foreign('shipment_idx')->references('shipment_idx')->on('shipment')->restrictOnDelete();
                $table->index(['trade_date', 'invoice_idx']);
                $table->index('partner_idx');
                $table->comment('거래명세서');
            });
        }
        if (!Schema::hasTable('invoice_line')) {
            Schema::create('invoice_line', function (Blueprint $table) {
                $table->id('invoice_line_idx')->comment('명세서 줄 IDX');
                $table->foreignId('invoice_idx')->comment('명세서')->constrained(table: 'invoice', column: 'invoice_idx')->cascadeOnDelete();
                $table->unsignedSmallInteger('line_no')->comment('순서');
                $table->unsignedBigInteger('item_idx')->nullable()->comment('품목 ( 참고 — 표시는 아래 저장 값 )');
                $table->string('item_code', 50)->nullable()->comment('품번 ( 그때 값 )');
                $table->string('item_name', 200)->comment('품명 ( 그때 값 )');
                $table->string('item_spec', 100)->nullable()->comment('규격 ( 그때 값 )');
                $table->string('unit', 20)->nullable()->comment('단위');
                $table->decimal('qty', 18, 6)->default(0)->comment('수량');
                $table->decimal('unit_price', 18, 4)->default(0)->comment('단가');
                $table->decimal('supply', 18, 2)->default(0)->comment('공급가액');
                $table->decimal('tax', 18, 2)->default(0)->comment('세액');
                $table->string('remark', 200)->nullable()->comment('비고');
                $table->foreign('item_idx')->references('item_idx')->on('item')->nullOnDelete();
                $table->index(['invoice_idx', 'line_no']);
                $table->comment('거래명세서 줄');
            });
        }
    }

    public function down(): void {
        Schema::dropIfExists('invoice_line');
        Schema::dropIfExists('invoice');
    }
};
