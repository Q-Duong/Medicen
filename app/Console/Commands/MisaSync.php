<?php

namespace App\Console\Commands;

use App\Services\Misa\MisaClient;
use App\Services\Misa\MisaDebtSync;
use App\Services\Misa\MisaPaymentPush;
use Illuminate\Console\Command;

/** Lấy công nợ phải thu / phải trả từ MISA AMIS + kết quả các phiếu thu đã đẩy (chạy theo lịch, bỏ qua nếu chưa thiết lập). */
class MisaSync extends Command
{
    protected $signature = 'misa:sync';

    protected $description = 'Đồng bộ công nợ từ MISA AMIS Kế toán và cập nhật kết quả phiếu thu đã đẩy';

    public function handle(MisaDebtSync $debts, MisaPaymentPush $push, MisaClient $client): int
    {
        if (!MisaClient::configured()) {
            $this->info('Chưa thiết lập kết nối MISA, bỏ qua.');

            return self::SUCCESS;
        }
        $push->dictionaries(true);
        $r = $debts->sync();
        $n = $push->applyResults($client->callbackResults(now()->subDays(7)->toDateString(), now()->addDay()->toDateString()));
        $this->info("Công nợ MISA: {$r['receivable']} phải thu, {$r['payable']} phải trả. Cập nhật kết quả {$n} phiếu thu.");

        return self::SUCCESS;
    }
}
