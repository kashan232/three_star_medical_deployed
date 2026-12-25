<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

class RentReceipt extends Model
{
    protected $guarded = [];

    protected $casts = [
        'receipt_date' => 'date',
        'amount'       => 'decimal:2',
    ];

    public function account()
    {
        return $this->belongsTo(Account::class, 'account_id');
    }

    public function incomeAccount()
    {
        return $this->belongsTo(Account::class, 'income_account_id');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public static function generateReceiptNo(?int $branchId = null): string
    {
        $prefix = 'RENT-';

        $lastNumbers = static::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->where('receipt_no', 'like', $prefix . '%')
            ->pluck('receipt_no');

        $max = 0;
        foreach ($lastNumbers as $no) {
            if (preg_match('/^RENT-(\d+)$/', (string) $no, $m)) {
                $num = (int) $m[1];
                if ($num > $max) {
                    $max = $num;
                }
            }
        }

        $next = $max + 1;
        do {
            $candidate = $prefix . str_pad((string) $next, 4, '0', STR_PAD_LEFT);
            $exists = static::where('receipt_no', $candidate)->exists();
            if ($exists) {
                $next++;
            }
        } while ($exists);

        return $candidate;
    }

    public function getRentMonthLabelAttribute(): string
    {
        if (empty($this->rent_month)) {
            return '-';
        }

        try {
            return Carbon::createFromFormat('Y-m', $this->rent_month)->format('M Y');
        } catch (\Throwable $e) {
            return (string) $this->rent_month;
        }
    }
}
