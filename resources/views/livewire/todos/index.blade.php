<?php

use App\Models\Entry;
use App\Models\Investment;
use App\Models\Loan;
use App\Models\Todo;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/*
 * To-dos: a simple list. An item has a title, an optional due day, and may
 * point at an investment, a loan or a transaction. `?investment=`,
 * `?loan=` and `?entry=` fill the link in, from those pages' "Add a to-do".
 * Open items first, soonest due first; done ones below, latest first.
 */
new #[Title('To-dos · Finances')] class extends Component {
    #[Url(as: 'investment', history: false)]
    public $investment_param = null;

    #[Url(as: 'loan', history: false)]
    public $loan_param = null;

    #[Url(as: 'entry', history: false)]
    public $entry_param = null;

    public ?int $editing = null;

    public string $title = '';

    public string $due_on = '';

    /** "investment:3", "loan:2", or "" for none. */
    public string $link = '';

    public ?int $entry_id = null;

    public function mount(): void
    {
        if (is_numeric($this->investment_param) && Investment::find((int) $this->investment_param)) {
            $this->link = 'investment:'.(int) $this->investment_param;
        } elseif (is_numeric($this->loan_param) && Loan::find((int) $this->loan_param)) {
            $this->link = 'loan:'.(int) $this->loan_param;
        } elseif (is_numeric($this->entry_param) && Entry::find((int) $this->entry_param)) {
            $this->entry_id = (int) $this->entry_param;
        }
        $this->investment_param = $this->loan_param = $this->entry_param = null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:200'],
            'due_on' => ['nullable', 'date'],
            'link' => ['nullable', 'string', function ($attribute, $value, $fail) {
                if ($value !== '' && $value !== null && $this->parsedLink() === null) {
                    $fail('That investment or loan is gone. Pick another, or none.');
                }
            }],
            'entry_id' => ['nullable', 'integer', 'exists:entries,id'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'title.required' => 'Say what to do, such as Pine Street valuation.',
            'title.max' => 'Keep it to 200 characters; put the rest in the item it points at.',
            'due_on.date' => 'Give the day as a date, such as 2026-12-14, or leave it empty.',
            'entry_id.exists' => 'That transaction is gone. Remove the link and save again.',
        ];
    }

    /** @return array{investment_id: int|null, loan_id: int|null}|null */
    private function parsedLink(): ?array
    {
        if ($this->link === '') {
            return ['investment_id' => null, 'loan_id' => null];
        }
        [$type, $id] = array_pad(explode(':', $this->link, 2), 2, '');
        if ($type === 'investment' && ctype_digit($id) && Investment::find((int) $id)) {
            return ['investment_id' => (int) $id, 'loan_id' => null];
        }
        if ($type === 'loan' && ctype_digit($id) && Loan::find((int) $id)) {
            return ['investment_id' => null, 'loan_id' => (int) $id];
        }

        return null;
    }

    public function save(): void
    {
        $this->title = trim($this->title);
        $this->validate();

        $values = [
            'title' => $this->title,
            'due_on' => $this->due_on !== '' ? Carbon::parse($this->due_on)->toDateString() : null,
            'entry_id' => $this->entry_id,
            ...$this->parsedLink(),
        ];

        if ($this->editing !== null) {
            $todo = Todo::find($this->editing);
            if (! $todo) {
                $this->addError('title', 'That to-do was deleted meanwhile. Save again to add it as new.');
                $this->editing = null;

                return;
            }
            $todo->update($values);
        } else {
            Todo::create($values);
        }

        $this->cancel();
    }

    public function edit(int $id): void
    {
        $todo = Todo::find($id);
        if (! $todo) {
            return;
        }
        $this->resetValidation();
        $this->editing = $todo->id;
        $this->title = $todo->title;
        $this->due_on = $todo->due_on?->toDateString() ?? '';
        $this->link = $todo->investment_id ? 'investment:'.$todo->investment_id : ($todo->loan_id ? 'loan:'.$todo->loan_id : '');
        $this->entry_id = $todo->entry_id;
    }

    public function cancel(): void
    {
        $this->reset('editing', 'title', 'due_on', 'link', 'entry_id');
        $this->resetValidation();
    }

    public function unlinkEntry(): void
    {
        $this->entry_id = null;
    }

    public function toggle(int $id): void
    {
        $todo = Todo::find($id);
        $todo?->update(['done_on' => $todo->done_on ? null : now(config('finances.timezone'))->toDateString()]);
    }

    public function delete(int $id): void
    {
        Todo::query()->whereKey($id)->delete();
        if ($this->editing === $id) {
            $this->cancel();
        }
    }

    public function with(): array
    {
        $today = Carbon::parse(now(config('finances.timezone'))->toDateString());

        return [
            'today' => $today,
            'open' => Todo::query()->open()->with(['investment', 'loan', 'entry'])
                ->orderByRaw('due_on is null')->orderBy('due_on')->orderBy('id')->get(),
            'done' => Todo::query()->whereNotNull('done_on')->with(['investment', 'loan', 'entry'])
                ->orderByDesc('done_on')->orderByDesc('id')->limit(30)->get(),
            'investments' => Investment::query()->orderBy('name')->get(['id', 'name']),
            'loans' => Loan::query()->orderBy('name')->get(['id', 'name']),
            'entry' => $this->entry_id ? Entry::find($this->entry_id) : null,
        ];
    }
}; ?>

<div class="grid gap-8">
    <header>
        <h1>To-dos <span class="ml-1 text-sm font-normal text-slate-soft">{{ $open->count() }}</span></h1>
    </header>

    <section aria-labelledby="todo-form" class="rounded-md border border-rule bg-surface p-4">
        <h2 id="todo-form" class="mb-4">{{ $editing ? 'Change the to-do' : 'New to-do' }}</h2>
        <form wire:submit="save" class="grid gap-4 sm:grid-cols-[minmax(0,1fr)_11rem]">
            <flux:input wire:model="title" label="What to do" placeholder="Pine Street valuation" autocomplete="off" />
            <flux:input wire:model="due_on" type="date" label="Due (optional)" />
            <flux:select wire:model="link" label="About (optional)">
                <option value="">Nothing in particular</option>
                @if ($investments->isNotEmpty())
                    <optgroup label="Investments">
                        @foreach ($investments as $investment)
                            <option value="investment:{{ $investment->id }}">{{ $investment->name }}</option>
                        @endforeach
                    </optgroup>
                @endif
                @if ($loans->isNotEmpty())
                    <optgroup label="Loans">
                        @foreach ($loans as $loan)
                            <option value="loan:{{ $loan->id }}">{{ $loan->name }}</option>
                        @endforeach
                    </optgroup>
                @endif
            </flux:select>
            <div class="flex items-end gap-2">
                <flux:button variant="primary" type="submit">{{ $editing ? 'Save' : 'Add to-do' }}</flux:button>
                @if ($editing)
                    <flux:button variant="ghost" wire:click="cancel">Cancel</flux:button>
                @endif
            </div>
            @if ($entry)
                <p class="text-sm text-slate sm:col-span-2">
                    About the transaction <a href="{{ $entry->url() }}" class="text-ink underline underline-offset-2" wire:navigate>{{ $entry->payee ?? $entry->kind->getLabel() }}, {{ $entry->date->format('M j') }}</a>
                    <button type="button" wire:click="unlinkEntry" class="ml-2 underline underline-offset-2 hover:text-ink">Remove the link</button>
                </p>
            @endif
            @error('entry_id') <p class="text-sm text-alert sm:col-span-2" role="alert">{{ $message }}</p> @enderror
        </form>
    </section>

    <section aria-labelledby="open-heading">
        <h2 id="open-heading" class="mb-2.5">Open <span class="ml-1 text-sm font-medium text-slate-soft">{{ $open->count() }}</span></h2>
        @if ($open->isEmpty())
            <p class="rounded-md border border-rule bg-surface px-3.5 py-2.5 text-slate">Nothing to do. Add an item above when something comes up.</p>
        @else
            <ul class="rounded-md border border-rule bg-surface">
                @foreach ($open as $todo)
                    @include('partials.todo-row', ['todo' => $todo, 'today' => $today])
                @endforeach
            </ul>
        @endif
    </section>

    @if ($done->isNotEmpty())
        <section aria-labelledby="done-heading">
            <h2 id="done-heading" class="mb-2.5">Done <span class="ml-1 text-sm font-medium text-slate-soft">{{ $done->count() }}</span></h2>
            <ul class="rounded-md border border-rule bg-surface">
                @foreach ($done as $todo)
                    @include('partials.todo-row', ['todo' => $todo, 'today' => $today])
                @endforeach
            </ul>
        </section>
    @endif
</div>
