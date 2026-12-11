<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CareRequestOffer extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_REFUSED = 'refused';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'care_request_id',
        'professional_id',
        'proposed_price',
        'proposed_date',
        'proposed_time',
        'message',
        'status',
        'refusal_reason',
        'responded_at',
    ];

    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'care_request_id' => 'integer',
            'professional_id' => 'integer',
            'proposed_price' => 'float',
            'proposed_date' => 'date:Y-m-d',
            'responded_at' => 'datetime',
        ];
    }

    public function careRequest(): BelongsTo
    {
        return $this->belongsTo(CareRequest::class);
    }

    public function professional(): BelongsTo
    {
        return $this->belongsTo(User::class, 'professional_id');
    }
}
