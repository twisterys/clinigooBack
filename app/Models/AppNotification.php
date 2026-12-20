<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AppNotification extends Model
{
    use HasFactory, MassPrunable;

    public const READ_RETENTION_DAYS = 90;

    public const MAX_RETENTION_DAYS = 180;

    public const TYPE_NEW_CARE_REQUEST = 'new_care_request';

    public const TYPE_OFFER_RECEIVED = 'offer_received';

    public const TYPE_OFFER_ACCEPTED = 'offer_accepted';

    public const TYPE_OFFER_REFUSED = 'offer_refused';

    public const TYPE_OFFER_NOT_SELECTED = 'offer_not_selected';

    public const TYPE_CARE_REQUEST_CANCELLED = 'care_request_cancelled';

    public const TYPE_CARE_REQUEST_NO_OFFERS = 'care_request_no_offers';

    public const TYPE_VISIT_STARTED = 'visit_started';

    public const TYPE_VISIT_COMPLETED = 'visit_completed';

    public const TYPE_VISIT_CANCELLED = 'visit_cancelled';

    public const TYPE_MESSAGE = 'message';

    protected $table = 'app_notifications';

    protected $fillable = [
        'user_id',
        'type',
        'title',
        'body',
        'data',
        'read_at',
    ];

    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'user_id' => 'integer',
            'data' => 'array',
            'read_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Read notifications expire first; anything else is removed after the maximum retention.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where(function (Builder $query): void {
            $query->where('created_at', '<', now()->subDays(self::MAX_RETENTION_DAYS))
                ->orWhere(function (Builder $read): void {
                    $read->whereNotNull('read_at')
                        ->where('created_at', '<', now()->subDays(self::READ_RETENTION_DAYS));
                });
        });
    }

    /**
     * Format consistently for both patient and professional mobile apps.
     *
     * @return array<string, mixed>
     */
    public function toApiArray(): array
    {
        $created = $this->created_at?->toIso8601String();

        return [
            'id' => $this->id,
            'type' => $this->type,
            'title' => $this->title,
            'body' => $this->body,
            'data' => $this->data ?? (object) [],
            'read' => $this->read_at !== null,
            'read_at' => $this->read_at?->toIso8601String(),
            'created' => $created,
            'created_at' => $created,
        ];
    }
}
