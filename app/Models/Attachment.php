<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A file linked to an entry: a receipt, a statement, a contract. */
class Attachment extends Model
{
    protected $fillable = ['entry_id', 'disk', 'path', 'name', 'mime', 'size'];

    /** @return BelongsTo<Entry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(Entry::class);
    }
}
