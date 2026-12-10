<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EasyEBillingCollectorReceive extends Model
{
    use HasFactory;

    protected $table = 'easyebilling_collector_receives';

    protected $fillable = [
        'collected_by',
        'from_date',
        'to_date',
        'cash_collection',
        'other_collection',
        'total_collection',
        'received_cash',
        'difference',
        'other_verified',
        'note',
        'received_by_user_id',
        'received_at',
    ];

    protected $casts = [
        'from_date' => 'date:Y-m-d',
        'to_date' => 'date:Y-m-d',
        'cash_collection' => 'float',
        'other_collection' => 'float',
        'total_collection' => 'float',
        'received_cash' => 'float',
        'difference' => 'float',
        'other_verified' => 'boolean',
        'received_at' => 'datetime',
    ];

    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by_user_id');
    }
}
