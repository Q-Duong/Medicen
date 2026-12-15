<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Biên bản bàn giao kết quả X-quang cho một đơn vị (một sheet của file thống kê tháng). */
class ResultHandover extends Model
{
    protected $fillable = ['unit_id', 'unit_label', 'handover_date', 'month', 'rows', 'order_ids', 'total_cases', 'prepared_by', 'created_by'];

    protected $casts = ['rows' => 'array', 'order_ids' => 'array', 'handover_date' => 'date'];
}
