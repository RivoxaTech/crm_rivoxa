<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ProjectItem extends Model
{
    protected $guarded = [];
    protected $casts = [
        'unit_price' => 'float', 'quantity' => 'float', 'amount' => 'float', 'cost' => 'float',
        'is_free' => 'boolean', 'is_addon' => 'boolean', 'added_on' => 'date:Y-m-d',
    ];

    /** The domain / hosting record kept for this line, when it sells one. */
    public function service(): HasOne
    {
        return $this->hasOne(ClientService::class, 'project_item_id');
    }
}
