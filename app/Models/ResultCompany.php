<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Công ty trong lưu trữ kết quả X-quang (migration 2026_12_04_100000): thuộc một đơn vị (unit_label / unit_id).
 * So sánh kết quả cũ tìm trong cùng đơn vị + công ty. merged_into_id: tên viết khác giữa các năm đã gộp vào công ty khác.
 */
class ResultCompany extends Model
{
    protected $fillable = ['unit_id', 'unit_label', 'name', 'name_key', 'merged_into_id'];

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function batches(): HasMany
    {
        return $this->hasMany(ResultBatch::class);
    }
}
