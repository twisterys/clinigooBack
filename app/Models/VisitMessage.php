<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VisitMessage extends Model
{
    use HasFactory;

    public const ROLE_PATIENT = 'patient';

    public const ROLE_PROFESSIONAL = 'professional';

    protected $fillable = [
        'visit_id',
        'sender_id',
        'sender_role',
        'body',
        'read_at',
    ];

    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'visit_id' => 'integer',
            'sender_id' => 'integer',
            'read_at' => 'datetime',
        ];
    }

    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }
}
