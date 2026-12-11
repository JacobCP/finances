<?php

namespace App\Rules;

use App\Support\Name;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * No other row has this name, ignoring case and spaces: "month money " is
 * "Month Money". The database's own unique index compares exactly, and the
 * command bar does not, so this is the check that counts. Names are few, so
 * they are compared here rather than with a database-specific collation.
 * The message says what to do next, as every message here does.
 */
class UniqueName implements ValidationRule
{
    /** @param  (Closure(Builder): mixed)|null  $scope */
    public function __construct(
        private string $table,
        private string $message,
        private ?int $ignore = null,
        private ?Closure $scope = null,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $key = Name::key((string) $value);

        $taken = DB::table($this->table)
            ->when($this->ignore, fn ($q) => $q->where('id', '!=', $this->ignore))
            ->when($this->scope, fn ($q) => ($this->scope)($q))
            ->pluck('name')
            ->contains(fn ($name) => Name::key($name) === $key);

        if ($taken) {
            $fail($this->message);
        }
    }
}
