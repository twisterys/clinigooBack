<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Firebase Cloud Messaging registration of one app installation.
 *
 * @property int $id
 * @property int $user_id
 * @property string $token
 * @property string $locale
 */
class DeviceToken extends Model
{
    use HasFactory;

    public const LOCALES = ['fr', 'ar', 'en'];

    protected $fillable = [
        'user_id',
        'token',
        'locale',
    ];

    protected $hidden = [
        'token',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
