<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VipSale extends Model
{
    public const SOURCE_MAKETOU = 'maketou';

    public const SOURCE_WHATSAPP = 'whatsapp';

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_FREE = 'free';

    protected $fillable = [
        'user_id',
        'level',
        'source',
        'days',
        'amount',
        'reference',
        'recorded_by',
        'sold_at',
    ];

    protected function casts(): array
    {
        return [
            'days' => 'integer',
            'amount' => 'integer',
            'sold_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function sourceLabel(string $source): string
    {
        return match ($source) {
            self::SOURCE_MAKETOU => 'En ligne (MAKETOU)',
            self::SOURCE_WHATSAPP => 'Clé WhatsApp',
            self::SOURCE_MANUAL => 'Activation manuelle',
            self::SOURCE_FREE => 'Offert',
            default => ucfirst($source),
        };
    }
}
