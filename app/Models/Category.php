<?php

namespace App\Models;

use App\Enums\CategoryKind;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An income or expense category, one level of subcategories under it. An
 * income category's `maaser_rate` is its default ma'aser rate in basis
 * points (App\Support\Maaser::rateOf).
 */
class Category extends Model
{
    use HasFactory;

    protected $fillable = ['parent_id', 'name', 'kind', 'maaser_rate'];

    protected function casts(): array
    {
        return ['kind' => CategoryKind::class, 'maaser_rate' => 'integer'];
    }

    /** @return BelongsTo<Category, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    /** @return HasMany<Category, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(Category::class, 'parent_id')->orderBy('name');
    }

    /** "Food: Groceries" for a subcategory, "Food" for a top one. */
    public function fullName(): string
    {
        return $this->parent ? $this->parent->name.': '.$this->name : $this->name;
    }
}
