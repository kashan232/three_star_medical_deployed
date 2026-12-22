<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class DeliveryNote extends Model
{
    protected $guarded = [];

    public function sale()
    {
        return $this->belongsTo(Sale::class);
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function items()
    {
        return $this->hasMany(DeliveryNoteItem::class, 'dc_note_id');
    }

    public function payments()
    {
        return $this->hasMany(CustomerPayment::class, 'dc_note_id');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * Generate DC number in format {saleSeq}{dcCount padded to 3}.
     *
     * saleSeq = sequential position of this sale_id among all sales that have had DCs
     *           (determined by the order in which each sale_id first appeared in delivery_notes).
     * dcCount = number of DCs already created for this sale + 1.
     *
     * Examples:
     *   Sale A first DC  → 1001
     *   Sale A second DC → 1002
     *   Sale B first DC  → 2001
     *   Sale B second DC → 2002
     *
     * @param  int  $saleId   The sale_id this DC belongs to (required for new format).
     * @param  int|null $branchId  Branch scope (kept for backward compat, not used in numbering).
     */
    public static function generateDcNo(?int $saleId, ?int $branchId = null): string
    {
        if ($saleId === null) {
            $maxNum = (int) (self::where('dc_no', 'REGEXP', '^0-[0-9]+$')
                ->selectRaw('MAX(CAST(SUBSTRING(dc_no, 3) AS UNSIGNED)) as max_num')
                ->value('max_num') ?? 0);

            $num = $maxNum + 1;
            do {
                $candidate = '0-' . str_pad($num, 2, '0', STR_PAD_LEFT);
                $num++;
            } while (self::where('dc_no', $candidate)->exists());

            return $candidate;
        }

        // 1. Reuse existing non-zero prefix for this sale_id if one already exists
        $salePrefix = self::where('sale_id', $saleId)
            ->where('dc_no', 'REGEXP', '^[1-9][0-9]*-[0-9]+$')
            ->orderBy('id', 'asc')
            ->value('dc_no');

        if ($salePrefix && preg_match('/^([1-9][0-9]*)-/', $salePrefix, $m)) {
            $saleSeq = (int) $m[1];
        } else {
            // Otherwise take MAX existing non-zero prefix + 1 so rank shifts never collide
            $maxPrefix = (int) (self::where('dc_no', 'REGEXP', '^[1-9][0-9]*-[0-9]+$')
                ->selectRaw("MAX(CAST(SUBSTRING_INDEX(dc_no, '-', 1) AS UNSIGNED)) as max_prefix")
                ->value('max_prefix') ?? 0);
            $saleSeq = $maxPrefix + 1;
        }

        // 2. Find highest sequence number already used for this prefix and guarantee uniqueness
        $maxDc = (int) (self::where('dc_no', 'REGEXP', '^' . $saleSeq . '-[0-9]+$')
            ->selectRaw("MAX(CAST(SUBSTRING_INDEX(dc_no, '-', -1) AS UNSIGNED)) as max_seq")
            ->value('max_seq') ?? 0);

        $nextDc = $maxDc + 1;
        do {
            $candidate = $saleSeq . '-' . str_pad($nextDc, 2, '0', STR_PAD_LEFT);
            $nextDc++;
        } while (self::where('dc_no', $candidate)->exists());

        return $candidate;
    }
}
