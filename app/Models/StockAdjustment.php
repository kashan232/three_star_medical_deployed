<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockAdjustment extends Model
{
    protected $guarded = [];

    protected $casts = [
        'adjustment_date' => 'date',
        'old_qty'         => 'decimal:2',
        'new_qty'         => 'decimal:2',
        'qty_change'      => 'decimal:2',
    ];

    public function branch()
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function batch()
    {
        return $this->belongsTo(ProductBatch::class, 'product_batch_id');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public static function generateAdjustmentNo(?int $branchId = null): string
    {
        $prefix = 'ADJ-';

        $lastNumbers = static::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->where('adjustment_no', 'like', $prefix . '%')
            ->pluck('adjustment_no');

        $max = 0;
        foreach ($lastNumbers as $no) {
            if (preg_match('/^ADJ-(\d+)$/', (string) $no, $m)) {
                $num = (int) $m[1];
                if ($num > $max) {
                    $max = $num;
                }
            }
        }

        $next = $max + 1;
        do {
            $candidate = $prefix . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
            $exists = static::where('adjustment_no', $candidate)->exists();
            if ($exists) {
                $next++;
            }
        } while ($exists);

        return $candidate;
    }
}
