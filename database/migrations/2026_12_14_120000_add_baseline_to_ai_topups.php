<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ai_topups.baseline_usd: với "Số dư thật" ghi trong ngày, chi phí Anthropic đã báo cho ngày đó lúc ghi
 * (số dư trên Console đã trừ khoản này) → số dư ước tính chỉ trừ phần phát sinh sau, không trừ hai lần.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('ai_topups', 'baseline_usd')) {
            Schema::table('ai_topups', function (Blueprint $t) {
                $t->decimal('baseline_usd', 12, 4)->default(0)->after('amount_usd');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('ai_topups', 'baseline_usd')) {
            Schema::table('ai_topups', fn (Blueprint $t) => $t->dropColumn('baseline_usd'));
        }
    }
};
