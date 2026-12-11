<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One day's real rate, CAD per USD in millionths (App\Support\Rate). */
class ExchangeRate extends Model
{
    protected $fillable = ['date', 'rate'];

    protected function casts(): array
    {
        return ['date' => 'date', 'rate' => 'integer'];
    }
}
