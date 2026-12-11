<?php

namespace App\Models\Tax;

use Illuminate\Database\Eloquent\Model;

/** Một lần chạy cập nhật thuế (tax:daily / tax:learn) */
class TaxUpdateRun extends Model
{
    protected $table = 'tax_update_runs';
    protected $fillable = ['kind', 'status', 'new_items', 'updated_items', 'searches', 'input_tokens', 'output_tokens', 'summary', 'error', 'snapshot'];
    protected $casts = ['snapshot' => 'array'];
}
