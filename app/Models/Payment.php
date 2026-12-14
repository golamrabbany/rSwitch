<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id', 'amount', 'currency', 'payment_method',
        'gateway_transaction_id', 'gateway_response',
        'recharged_by', 'notes', 'status', 'completed_at',
        'transaction_id', 'reseller_transaction_id', 'invoice_id',
        'paid_at', 'payment_reference', 'payer_account',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:4',
            'gateway_response' => 'array',
            'completed_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function rechargedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recharged_by');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function resellerTransaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class, 'reseller_transaction_id');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }
}
