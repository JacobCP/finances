<?php

use App\Models\Account;
use App\Models\Category;
use App\Models\Envelope;
use App\Models\Rule;
use App\Support\Rules;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/*
 * Rules: how new transactions place themselves. A rule names words in the
 * payee, and optionally an account and a direction; what it matches goes
 * whole to its envelope, with its category, and a cleaner payee if given.
 * Only rules assign on their own (.specs/finances.md).
 */
new #[Title('Rules · Finances')] class extends Component {
    public ?int $editing = null;

    public string $match = '';

    public ?string $account_id = null;

    public string $direction = 'any';

    public ?string $envelope_id = null;

    public ?string $category_id = null;

    public string $payee = '';

    public ?string $said = null;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'match' => ['required', 'string', 'min:2', 'max:200'],
            'account_id' => ['nullable', 'exists:accounts,id'],
            'direction' => ['required', 'in:any,in,out'],
            'envelope_id' => ['required', 'exists:envelopes,id'],
            'category_id' => ['nullable', 'exists:categories,id'],
            'payee' => ['nullable', 'string', 'max:200'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'match.required' => 'Type the words the payee contains, such as KROGER.',
            'match.min' => 'Type at least two letters, so the rule does not catch everything.',
            'match.max' => 'Keep the words to 200 characters.',
            'account_id.exists' => 'That account is gone. Pick another, or every account.',
            'envelope_id.required' => 'Pick the envelope these go to.',
            'envelope_id.exists' => 'That envelope is gone. Pick another.',
            'category_id.exists' => 'That category is gone. Pick another.',
            'payee.max' => 'Keep the payee to 200 characters.',
        ];
    }

    public function edit(int $id): void
    {
        $rule = Rule::findOrFail($id);
        $this->editing = $rule->id;
        $this->match = $rule->match;
        $this->account_id = $rule->account_id ? (string) $rule->account_id : null;
        $this->direction = $rule->direction;
        $this->envelope_id = (string) $rule->envelope_id;
        $this->category_id = $rule->category_id ? (string) $rule->category_id : null;
        $this->payee = (string) $rule->payee;
        $this->said = null;
    }

    public function cancel(): void
    {
        $this->reset('editing', 'match', 'account_id', 'direction', 'envelope_id', 'category_id', 'payee');
        $this->resetErrorBag();
    }

    public function save(): void
    {
        // Trimmed first, so "  a " can't pass as two letters.
        $this->match = trim($this->match);
        $this->payee = trim($this->payee);
        $this->validate();

        $fields = [
            'match' => trim($this->match),
            'account_id' => $this->account_id ?: null,
            'direction' => $this->direction,
            'envelope_id' => (int) $this->envelope_id,
            'category_id' => $this->category_id ?: null,
            'payee' => trim($this->payee) ?: null,
        ];

        $rule = $this->editing ? Rule::find($this->editing) : null;
        $rule ? $rule->update($fields) : Rule::create($fields);

        $this->said = ($rule ? 'Saved the rule.' : 'Added the rule.').' It places new transactions; run it on what waits in Review with Run rules.';
        $this->cancel();
    }

    public function delete(int $id): void
    {
        Rule::whereKey($id)->delete();
        if ($this->editing === $id) {
            $this->cancel();
        }
        $this->said = 'Removed the rule. What it placed stays where it is.';
    }

    public function run(): void
    {
        $placed = (new Rules)->applyToWaiting();
        $this->said = $placed > 0 ? "Placed {$placed} waiting in Review." : 'No rule matches what waits in Review.';
        if ($placed > 0) {
            $this->dispatch('ledger-changed');
        }
    }

    public function with(): array
    {
        return [
            'list' => Rule::query()->with(['account', 'envelope', 'category.parent'])->orderBy('match')->get(),
            'accounts' => Account::query()->orderBy('name')->get(),
            'envelopes' => Envelope::query()->orderBy('name')->get(),
            'categories' => Category::query()->whereNull('parent_id')->with('children')->orderBy('name')->get()->groupBy(fn (Category $c) => $c->kind->value),
        ];
    }
}; ?>

<div class="grid gap-8">
    <header class="flex flex-wrap items-baseline justify-between gap-3">
        <div>
            <h1>Rules <span class="ml-1 text-sm font-normal text-slate-soft">{{ $list->count() }}</span></h1>
            <p class="mt-1 text-sm text-slate">New transactions whose payee contains the words go straight to the envelope. Whatever no rule matches waits in Review.</p>
        </div>
        @if ($list->isNotEmpty())
            <flux:button size="sm" wire:click="run">Run rules on Review</flux:button>
        @endif
    </header>

    @if ($said)
        <p class="text-sm text-slate" role="status">{{ $said }}</p>
    @endif

    @if ($list->isNotEmpty())
        <div class="overflow-hidden rounded-md border border-rule bg-surface">
            <table class="w-full">
                <thead>
                    <tr class="border-b border-rule text-xs text-slate">
                        <th scope="col" class="px-3.5 py-2 text-left font-medium">Payee contains</th>
                        <th scope="col" class="hidden px-3.5 py-2 text-left font-medium desk:table-cell">On</th>
                        <th scope="col" class="px-3.5 py-2 text-left font-medium">Goes to</th>
                        <th scope="col" class="px-3.5 py-2"><span class="sr-only">Change</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($list as $rule)
                        <tr @class(['border-b border-rule last:border-b-0', 'bg-signal-wash' => $editing === $rule->id]) wire:key="rule-{{ $rule->id }}">
                            <td class="px-3.5 py-2">
                                <span class="font-mono text-sm">{{ $rule->match }}</span>
                                @if ($rule->payee)
                                    <span class="block text-xs text-slate">shown as {{ $rule->payee }}</span>
                                @endif
                                <span class="block text-xs text-slate desk:hidden">{{ $rule->account?->name ?? 'Every account' }}@if ($rule->direction !== 'any') · money {{ $rule->direction }}@endif</span>
                            </td>
                            <td class="hidden px-3.5 py-2 text-slate desk:table-cell">{{ $rule->account?->name ?? 'Every account' }}@if ($rule->direction !== 'any') · money {{ $rule->direction }}@endif</td>
                            <td class="px-3.5 py-2">
                                {{ $rule->envelope->name }}
                                @if ($rule->category)
                                    <span class="block text-xs text-slate">{{ $rule->category->fullName() }}</span>
                                @endif
                            </td>
                            <td class="whitespace-nowrap px-3.5 py-2 text-right text-xs">
                                <button type="button" wire:click="edit({{ $rule->id }})" class="text-slate underline underline-offset-2 hover:text-ink">Change</button>
                                <button type="button" wire:click="delete({{ $rule->id }})" wire:confirm="Remove the rule for {{ $rule->match }}?" class="ml-3 text-slate underline underline-offset-2 hover:text-ink">Remove</button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="-mt-5 text-xs text-slate">When two rules match, the one naming an account wins, then the one naming a direction, then the longer words.</p>
    @endif

    <section aria-labelledby="rule-form-heading" class="rounded-md border border-rule bg-surface p-4">
        <h2 id="rule-form-heading" class="mb-4">{{ $editing ? 'Change the rule' : 'Add a rule' }}</h2>
        <form wire:submit="save" class="grid gap-4 sm:grid-cols-2">
            <flux:input wire:model="match" label="Payee contains" placeholder="KROGER" autocomplete="off" class:input="font-mono" />
            <flux:input wire:model="payee" label="Show the payee as" placeholder="Kroger (optional)" autocomplete="off" />
            <flux:select wire:model="account_id" label="On account">
                <option value="">Every account</option>
                @foreach ($accounts as $account)
                    <option value="{{ $account->id }}">{{ $account->name }} · {{ $account->currency->value }}</option>
                @endforeach
            </flux:select>
            <flux:select wire:model="direction" label="Money">
                <option value="any">In or out</option>
                <option value="out">Out only</option>
                <option value="in">In only</option>
            </flux:select>
            <flux:select wire:model="envelope_id" label="Goes to envelope">
                <option value="">Pick one</option>
                @foreach ($envelopes as $envelope)
                    <option value="{{ $envelope->id }}">{{ $envelope->name }}</option>
                @endforeach
            </flux:select>
            <flux:select wire:model="category_id" label="Category">
                <option value="">None</option>
                @foreach (['expense' => 'Expense', 'income' => 'Income'] as $kind => $label)
                    @if (isset($categories[$kind]))
                        <optgroup label="{{ $label }}">
                            @foreach ($categories[$kind] as $category)
                                <option value="{{ $category->id }}">{{ $category->name }}</option>
                                @foreach ($category->children as $child)
                                    <option value="{{ $child->id }}">{{ $category->name }}: {{ $child->name }}</option>
                                @endforeach
                            @endforeach
                        </optgroup>
                    @endif
                @endforeach
            </flux:select>
            <div class="flex flex-wrap items-center gap-3 sm:col-span-2">
                <flux:button variant="primary" type="submit">{{ $editing ? 'Save' : 'Add rule' }}</flux:button>
                @if ($editing)
                    <flux:button variant="ghost" wire:click="cancel">Cancel</flux:button>
                @endif
            </div>
        </form>
    </section>
</div>
