<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Kết quả X-quang của một người trong một đợt. name_key + birth_year dùng để ghép người giữa các đợt. */
class ResultPerson extends Model
{
    protected $table = 'result_people';

    protected $fillable = ['result_batch_id', 'row_no', 'stt', 'employee_code', 'record_code', 'machine_name', 'name', 'name_key', 'birth_year', 'birth_date', 'gender',
        'is_abnormal', 'findings', 'conclusion', 'recommendation', 'ai_split', 'ai_split_hash'];

    protected $casts = ['is_abnormal' => 'boolean', 'birth_date' => 'date', 'ai_split' => 'array'];

    /** md5 chữ bác sĩ viết (mô tả + KL + ĐN): so với ai_split_hash để biết kết quả AI còn đúng với chữ hiện tại */
    public function sourceHash(): string
    {
        return md5(trim((string) $this->findings) . "\x1F" . trim((string) $this->conclusion) . "\x1F" . trim((string) $this->recommendation));
    }

    /** Kết quả AI (hoặc Kết quả đã sửa) còn dùng được: có và khớp chữ bác sĩ hiện tại */
    public function aiSplit(): ?array
    {
        return $this->ai_split && $this->ai_split_hash === $this->sourceHash() ? $this->ai_split : null;
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ResultBatch::class, 'result_batch_id');
    }
}
