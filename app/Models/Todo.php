<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One thing to do, with an optional due day, and optionally tied to an
 * investment, a loan or a transaction. Done is a day, not a flag, so the
 * list can show when.
 */
class Todo extends Model
{
    protected $fillable = ['title', 'due_on', 'done_on', 'investment_id', 'loan_id', 'entry_id'];

    protected function casts(): array
    {
        return ['due_on' => 'date', 'done_on' => 'date'];
    }

    /** @param  Builder<Todo>  $query */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('done_on');
    }

    /**
     * Open and due within the week ahead, overdue included: what the main
     * screen's Needs you and the nav count show.
     *
     * @param  Builder<Todo>  $query
     */
    public function scopeDueSoon(Builder $query): void
    {
        $query->whereNull('done_on')->whereNotNull('due_on')
            ->whereDate('due_on', '<=', Carbon::parse(now(config('finances.timezone'))->toDateString())->addDays(7));
    }

    /** @return BelongsTo<Investment, $this> */
    public function investment(): BelongsTo
    {
        return $this->belongsTo(Investment::class);
    }

    /** @return BelongsTo<Loan, $this> */
    public function loan(): BelongsTo
    {
        return $this->belongsTo(Loan::class);
    }

    /** @return BelongsTo<Entry, $this> */
    public function entry(): BelongsTo
    {
        return $this->belongsTo(Entry::class);
    }

    /**
     * What the item points at, as a label and a link, or null.
     *
     * @return array{label: string, url: string}|null
     */
    public function link(): ?array
    {
        if ($this->investment) {
            return ['label' => $this->investment->name, 'url' => route('investments.show', $this->investment)];
        }
        if ($this->loan) {
            return ['label' => 'Loan: '.$this->loan->name, 'url' => route('loans.show', $this->loan)];
        }
        if ($this->entry) {
            return ['label' => ($this->entry->payee ?? $this->entry->kind->getLabel()).', '.$this->entry->date->format('M j'), 'url' => $this->entry->url()];
        }

        return null;
    }
}
