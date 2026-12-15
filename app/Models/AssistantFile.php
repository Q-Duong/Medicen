<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

/**
 * File thả vào khung chat Trợ lý Kế toán (bảng assistant_files).
 * Trạng thái: cho (chờ bấm Nhập) → da_mo (đã mở trang đích) → da_luu (trang đích đã lưu / đã đọc xong, xóa bản trợ lý)
 *             da_nhap (sổ MISA đã nhập, xóa bản trợ lý) · bo (người dùng bỏ hoặc quá hạn, đã xóa file).
 */
class AssistantFile extends Model
{
    public const KEEP_DAYS = 7;

    protected $fillable = ['user_id', 'department', 'original_name', 'path', 'ext', 'size', 'kind', 'title', 'summary', 'detail', 'status', 'result'];

    protected $casts = ['detail' => 'array'];

    /** Xóa file trợ lý giữ (trang đích đã có bản riêng), giữ dòng để còn lịch sử */
    public function dropStored(string $status, ?string $result = null): void
    {
        Storage::disk('local')->delete($this->path);
        $this->update(['status' => $status] + ($result !== null ? ['result' => $result] : []));
    }

    /**
     * Trang đích lưu xong (Hợp đồng / Tài liệu gửi kèm assistant_file) hoặc đọc xong (bảng kê):
     * xóa bản trợ lý giữ và ghi nhật ký. Chỉ file của chính người đang đăng nhập.
     */
    public static function consume(mixed $id, string $where): void
    {
        if (!is_numeric($id) || !Auth::id()) {
            return;
        }
        $f = static::whereKey((int) $id)->where('user_id', Auth::id())->whereIn('status', ['cho', 'da_mo'])->first();
        if (!$f) {
            return;
        }
        $f->dropStored('da_luu', 'Đã lưu ở ' . $where . ' ' . now()->format('d/m H:i') . '.');
        ActivityLog::record('tro_ly_ai', 'nhap', 'File "' . $f->original_name . '" gửi qua Trợ lý Kế toán đã lưu ở ' . $where . ' (xóa bản trợ lý giữ tạm)');
    }

    /** Quá hạn giữ: xóa file (chạy hằng ngày, assistant:clean-files) */
    public static function cleanup(): int
    {
        $n = 0;
        static::whereIn('status', ['cho', 'da_mo'])->where('created_at', '<', now()->subDays(self::KEEP_DAYS))->orderBy('id')
            ->chunkById(100, function ($rows) use (&$n) {
                foreach ($rows as $f) {
                    $f->dropStored('bo', 'Quá ' . self::KEEP_DAYS . ' ngày chưa lưu, đã xóa file.');
                    $n++;
                }
            });

        return $n;
    }
}
