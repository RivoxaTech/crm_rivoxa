<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Profit handed to a partner before the project is closed. Counts as paid towards their share when it closes. */
class PartnerAdvance extends Model
{
    protected $guarded = [];
    protected $casts = ['amount' => 'float', 'given_on' => 'date:Y-m-d'];

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
