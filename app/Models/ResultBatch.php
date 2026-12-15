<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Một đợt chụp (một bảng tổng / một sheet) của một công ty. meta: dòng tiêu đề, kiểu cột, cảnh báo khi đọc,
 * abnormal_only = true nếu bảng tổng chỉ liệt kê người bất thường (bảng dạng Word cũ).
 */
class ResultBatch extends Model
{
    protected $fillable = ['result_company_id', 'order_id', 'shot_date', 'shot_date_to', 'body_part', 'total_declared', 'abnormal_declared',
        'people_count', 'abnormal_count', 'source', 'source_file', 'source_sheet', 'source_hash', 'meta'];

    protected $casts = ['meta' => 'array', 'shot_date' => 'date', 'shot_date_to' => 'date'];

    public function company(): BelongsTo
    {
        return $this->belongsTo(ResultCompany::class, 'result_company_id');
    }

    public function people(): HasMany
    {
        return $this->hasMany(ResultPerson::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
