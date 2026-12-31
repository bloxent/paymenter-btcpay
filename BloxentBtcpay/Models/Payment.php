<?php

namespace Paymenter\Extensions\Gateways\BloxentBtcpay\Models;

use App\Models\Gateway;
use App\Models\Invoice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    protected $table = 'ext_bxbtcpay_payments';

    protected $guarded = [];

    protected $casts = ['amount' => 'float', 'paid' => 'float', 'until' => 'datetime', 'looked_at' => 'datetime', 'booked_at' => 'datetime'];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function gateway(): BelongsTo
    {
        return $this->belongsTo(Gateway::class);
    }

    /** Money came, and the bill does not know of it. */
    public function waits(): bool
    {
        return $this->booked_at === null && (in_array($this->extra, ['PaidLate', 'PaidPartial'], true) && in_array($this->state, ['Expired', 'Invalid'], true));
    }
}
