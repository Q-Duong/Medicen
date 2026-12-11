<?php

namespace App\Models\Tax;

use Illuminate\Database\Eloquent\Model;

/** Một điều trong Kiến thức thuế (xem migration 2026_12_09_100000, App\Services\Tax\TaxKnowledgeBase) */
class TaxKnowledge extends Model
{
    use \App\Models\Concerns\RecordsActivity;

    public const STATUSES = ['pending' => 'Chờ xác nhận', 'confirmed' => 'Đã xác nhận', 'rejected' => 'Không dùng', 'expired' => 'Hết hiệu lực'];
    public const ORIGINS = ['seed' => 'Nạp ban đầu', 'web' => 'Tìm trên web', 'data' => 'Từ dữ liệu công ty', 'manual' => 'Kế toán thêm'];

    protected $table = 'tax_knowledge';
    protected $fillable = ['topic', 'title', 'content', 'legal_ref', 'effective_from', 'effective_to', 'source_name', 'source_url', 'status',
        'origin', 'fingerprint', 'impact', 'found_on', 'confirmed_by', 'confirmed_at', 'note'];
    protected $casts = ['effective_from' => 'date', 'effective_to' => 'date', 'found_on' => 'date', 'confirmed_at' => 'datetime'];

    public function confirmer()
    {
        return $this->belongsTo(\App\Models\User::class, 'confirmed_by');
    }

    public function scopeUsable($q)
    {
        return $q->whereIn('status', ['confirmed', 'pending']);
    }

    public static function fingerprintFor(string $title, ?string $legalRef = null): string
    {
        $norm = fn ($s) => preg_replace('/\s+/u', ' ', mb_strtolower(trim((string) $s)));

        return hash('sha256', $norm($title) . '|' . $norm($legalRef));
    }

    public function activityArea(): string
    {
        return 'kien_thuc_thue';
    }

    public function activityTitle(): string
    {
        return 'kiến thức thuế "' . mb_substr($this->title, 0, 80) . '"';
    }

    public function activityFields(): array
    {
        return ['title' => 'Tiêu đề', 'content' => 'Nội dung', 'status' => 'Trạng thái', 'legal_ref' => 'Văn bản', 'note' => 'Ghi chú',
            'effective_from' => 'Hiệu lực từ', 'effective_to' => 'Hiệu lực đến', 'topic' => 'Chủ đề'];
    }
}
