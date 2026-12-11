<?php

use App\Enums\CategoryKind;
use App\Enums\EntryKind;
use App\Models\Account;
use App\Models\Attachment;
use App\Models\Category;
use App\Models\Entry;
use App\Models\Envelope;
use App\Models\Tag;
use App\Support\Ledger;
use App\Support\Maaser;
use App\Models\Posting;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\On;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

/*
 * One transaction, new or existing: the account side (account, date, payee,
 * amount) and the envelope side as splits, each with its own envelope,
 * category, description and tags. Whatever the splits leave is still to
 * place. Notes and linked files belong to the whole transaction.
 *
 * Amounts are typed positive with a direction; a negative split goes the
 * other way (a refund inside a purchase).
 *
 * Ma'aser: when a split is income, saving sets the ma'aser aside into the
 * ma'aser envelope picked, at the full amount due on a new transaction
 * unless lowered (blank on an existing one, so a resave never takes what
 * Jacob chose to leave). When a split pays out of a ma'aser envelope, part
 * of it can be covered from another envelope: "25%" or an amount.
 */
new class extends Component {
    use WithFileUploads;

    public ?Entry $entry = null;

    public ?int $account_id = null;

    public string $date = '';

    public string $payee = '';

    public string $direction = 'out';

    public string $amount = '';

    public string $notes = '';

    /** @var list<array{envelope_id: int|string|null, amount: string, category_id: int|string|null, description: string, tags: list<int>}> */
    public array $splits = [];

    public $upload = null;

    public ?string $saved = null;

    public $maaser_into = null;

    public string $maaser_set_aside = '';

    public string $cover = '';

    public $cover_from = null;

    public function mount(?Entry $entry = null): void
    {
        $this->date = now(config('finances.timezone'))->toDateString();
        $this->maaser_into = Maaser::lastEnvelope();
        $this->cover_from = Maaser::lastCoverEnvelope();

        if ($entry?->exists && $entry->kind === EntryKind::Combined) {
            $this->redirectRoute('combined.show', $entry, navigate: true);

            return;
        }

        // A valuation, and an investment's or loan's opening, have no
        // account side: they live on the investment's or loan's page.
        if ($entry?->exists && ($entry->kind->holdsOriginals() || $entry->kind->isBetweenEnvelopes()
            || $entry->kind === EntryKind::Revaluation || ($entry->kind === EntryKind::Opening && $entry->isLinked()))) {
            $this->redirect($entry->url(), navigate: true);

            return;
        }

        if ($entry?->exists) {
            $this->entry = $entry->load('postings.tags', 'attachments');
            $this->date = $entry->date->toDateString();
            $this->payee = (string) $entry->payee;
            $this->notes = (string) $entry->notes;

            $accountSide = $entry->postings->whereNotNull('account_id')->first();
            $this->account_id = $accountSide?->account_id;
            $total = (int) $accountSide?->amount;
            $this->direction = $total > 0 ? 'in' : 'out';
            $this->amount = $accountSide ? Money::input(abs($total)) : '';
            $sign = $total > 0 ? 1 : -1;

            // Cash only: an investment's or loan's Assets or Loans posting is
            // written again from the account side, never a split.
            foreach ($entry->postings->whereNotNull('envelope_id')->where('bucket', \App\Enums\Bucket::Cash) as $posting) {
                $this->splits[] = [
                    'envelope_id' => $posting->envelope_id,
                    'amount' => Money::input($sign * $posting->amount),
                    'category_id' => $posting->category_id,
                    'description' => (string) $posting->description,
                    'tags' => $posting->tags->pluck('id')->all(),
                ];
            }
        } else {
            $this->account_id = Account::query()->orderBy('name')->value('id');
        }

        if ($this->splits === []) {
            $this->addSplit();
        }

        $this->fillUsualEnvelope();
    }

    #[On('ledger-changed')]
    public function refresh(): void {}

    public function updatedAccountId(): void
    {
        $this->fillUsualEnvelope();
    }

    /** The account's usual envelope goes into an empty first split. */
    private function fillUsualEnvelope(): void
    {
        if ($this->entry === null && $this->splits !== [] && empty($this->splits[0]['envelope_id'])) {
            $this->splits[0]['envelope_id'] = Account::query()->whereKey($this->account_id)->value('usual_envelope_id');
        }
    }

    public function addSplit(): void
    {
        $this->splits[] = ['envelope_id' => null, 'amount' => '', 'category_id' => null, 'description' => '', 'tags' => []];
    }

    public function removeSplit(int $index): void
    {
        unset($this->splits[$index]);
        $this->splits = array_values($this->splits);
    }

    public function toggleTag(int $index, int $tagId): void
    {
        if (! isset($this->splits[$index])) {
            return;
        }
        $tags = $this->splits[$index]['tags'] ?? [];
        $this->splits[$index]['tags'] = in_array($tagId, $tags, true)
            ? array_values(array_diff($tags, [$tagId]))
            : [...$tags, $tagId];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $amount = function ($attribute, $value, $fail) {
            if ($value !== '' && $value !== null && Money::parse($value) === null) {
                $fail('Type an amount, such as 84.20.');
            }
        };

        return [
            'account_id' => ['required', 'exists:accounts,id'],
            'date' => ['required', 'date'],
            'payee' => ['nullable', 'string', 'max:200'],
            'direction' => ['required', 'in:in,out'],
            'amount' => ['required', 'string', $amount],
            'notes' => ['nullable', 'string', 'max:5000'],
            'splits' => ['array'],
            'splits.*.envelope_id' => ['nullable', 'exists:envelopes,id'],
            'splits.*.amount' => ['nullable', 'string', $amount],
            'splits.*.category_id' => ['nullable', 'exists:categories,id'],
            'splits.*.description' => ['nullable', 'string', 'max:200'],
            'splits.*.tags' => ['array'],
            'splits.*.tags.*' => ['integer', 'exists:tags,id'],
            'maaser_into' => ['nullable', 'exists:envelopes,id'],
            'maaser_set_aside' => ['nullable', 'string', $amount],
            'cover' => ['nullable', 'string', 'max:20'],
            'cover_from' => ['nullable', 'exists:envelopes,id'],
            'upload' => ['nullable', 'file', 'max:12288', 'mimes:pdf,jpg,jpeg,png,webp,heic,gif,txt,csv,xlsx,xls,docx,doc,ofx,qfx,zip'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'account_id.required' => 'Pick the account. Add one under Accounts if there is none.',
            'account_id.exists' => 'Pick the account. Add one under Accounts if there is none.',
            'date.required' => 'Give the date, such as 2026-12-11.',
            'date.date' => 'Give the date, such as 2026-12-11.',
            'amount.required' => 'Type the amount, such as 84.20.',
            'payee.max' => 'Keep the payee to 200 characters.',
            'notes.max' => 'Keep the notes to 5,000 characters.',
            'splits.*.envelope_id.exists' => 'That envelope is gone. Pick another.',
            'splits.*.category_id.exists' => 'That category is gone. Pick another.',
            'splits.*.description.max' => 'Keep the description to 200 characters.',
            'splits.*.tags.*' => 'That tag is gone. Reload the page.',
            'maaser_into.exists' => "That envelope is gone. Pick another ma'aser envelope.",
            'cover.max' => 'Type a percent such as 25% or an amount such as 40.00.',
            'cover_from.exists' => 'That envelope is gone. Pick another.',
            'upload.max' => 'That file is over 12 MB. Link a smaller copy.',
            'upload.mimes' => 'Link a PDF, a picture, or an office or bank file.',
            'upload.file' => 'That did not arrive as a file. Try again.',
        ];
    }

    public function save(): void
    {
        if ($this->entry && ! $this->entry->kind->isPlacedLikeATransaction()) {
            return;
        }

        $this->validate();

        $sign = $this->direction === 'in' ? 1 : -1;
        $total = $sign * abs(Money::parse($this->amount));
        if ($total === 0) {
            $this->addError('amount', 'The amount is zero. Type what was spent or received.');

            return;
        }

        $splits = [];
        $placed = 0;
        foreach ($this->splits as $index => $split) {
            if (empty($split['envelope_id'])) {
                if (trim((string) $split['amount']) !== '') {
                    $this->addError("splits.$index.envelope_id", 'Pick the envelope for this part, or clear its amount.');

                    return;
                }

                continue;
            }

            // A blank amount takes what is left.
            $part = trim((string) $split['amount']) === '' ? null : $sign * Money::parse($split['amount']);
            $splits[$index] = [
                'envelope_id' => (int) $split['envelope_id'],
                'amount' => $part,
                'category_id' => $split['category_id'] ?: null,
                'description' => trim((string) $split['description']) ?: null,
                'tags' => array_map('intval', $split['tags'] ?? []),
            ];
            $placed += $part ?? 0;
        }

        $blank = array_keys(array_filter($splits, fn ($split) => $split['amount'] === null));
        if (count($blank) > 1) {
            $this->addError('splits.'.$blank[1].'.amount', 'Give this part an amount. Only one part can take what is left.');

            return;
        }
        if ($blank !== []) {
            $splits[$blank[0]]['amount'] = $total - $placed;
        }
        // A part that comes out at nothing is left off.
        $splits = array_filter($splits, fn ($split) => $split['amount'] !== 0);

        // Inside a combined line, the line holds the envelope side.
        if ($this->entry?->combined_id !== null && $this->entry) {
            $splits = [];
        }

        $form = $this->maaserForm();
        $setAside = trim($this->maaser_set_aside) === '' ? null : abs(Money::parse($this->maaser_set_aside));
        if ($form['income'] && ($setAside ?? ($this->entry ? 0 : 1)) > 0
            && Envelope::query()->where('is_maaser', true)->exists()
            && ! Envelope::query()->whereKey($this->maaser_into)->where('is_maaser', true)->exists()) {
            $this->addError('maaser_into', "Pick the ma'aser envelope to set it aside into, or type 0 to set nothing aside now.");

            return;
        }
        $cover = null;
        if (trim($this->cover) !== '' && $form['paid'] > 0) {
            $cover = Maaser::coverAmount($this->cover, $form['paid']);
            if ($cover === null) {
                $this->addError('cover', 'Type a percent such as 25% or an amount up to '.Money::format($form['paid']).'.');

                return;
            }
            if (empty($this->cover_from) || (int) $this->cover_from === $form['paidFrom']) {
                $this->addError('cover_from', "Pick the envelope that covers it, other than the ma'aser envelope.");

                return;
            }
        }

        $account = Account::findOrFail($this->account_id);
        $date = Carbon::parse($this->date);
        $payee = trim($this->payee) ?: null;
        $notes = trim($this->notes) ?: null;

        if ($this->entry) {
            try {
                Ledger::updateTransaction($this->entry, $account, $date, $payee, $total, array_values($splits), $notes);
            } catch (InvalidArgumentException $error) {
                $this->addError('account_id', $error->getMessage());

                return;
            }
            $this->saved = 'Saved.'.$this->afterSave($this->entry->fresh(), $setAside, $cover);
            $this->dispatch('ledger-changed');
            $this->mountFresh();

            return;
        }

        $entry = Ledger::recordTransaction($account, $date, $payee, $total, array_values($splits), $notes);
        $note = $this->afterSave($entry, $setAside, $cover);
        if ($note !== '') {
            session()->flash('maaser', trim($note));
        }
        $this->redirectRoute('transactions.show', $entry, navigate: true);
    }

    /**
     * Set ma'aser aside and cover a payment out of a ma'aser envelope, as
     * the form asked, once the transaction is saved. Returns what it did.
     */
    private function afterSave(Entry $entry, ?int $setAside, ?int $cover): string
    {
        $note = '';

        if (Maaser::isIncome($entry)) {
            $left = Maaser::figure($entry)['due'] - Maaser::taken($entry);
            $amount = $setAside ?? ($this->entry ? 0 : max(0, $left));
            $into = Envelope::query()->whereKey($this->maaser_into)->first();
            $from = Envelope::query()->whereKey(Maaser::sourceOf($entry))->first();
            if ($amount > 0 && $into && $from && ! $from->is($into)) {
                Ledger::setAsideMaaser($entry, $from, $into, $amount, $entry->date);
                $note .= ' Set aside '.Money::format($amount).' ma\'aser into '.$into->name.'.';
            }
        }

        if ($cover !== null) {
            $paidFrom = $this->paidFromMaaser($entry);
            $from = Envelope::query()->whereKey($this->cover_from)->first();
            if ($paidFrom && $from && ! $from->is($paidFrom)) {
                Ledger::coverMaaser($entry, $from, $paidFrom, $cover, $entry->date);
                $note .= ' Covered '.Money::format($cover).' from '.$from->name.'.';
            }
        }

        return $note;
    }

    /** The ma'aser envelope a saved payment took the most out of. */
    private function paidFromMaaser(Entry $entry): ?Envelope
    {
        $id = $entry->envelopePostings()
            ->where('amount', '<', 0)
            ->whereIn('envelope_id', Envelope::query()->where('is_maaser', true)->select('id'))
            ->selectRaw('envelope_id, sum(amount) as total')
            ->groupBy('envelope_id')
            ->orderBy('total')
            ->value('envelope_id');

        return $id ? Envelope::find($id) : null;
    }

    /**
     * The ma'aser side of the form as it stands, before saving: the income
     * parts (unsaved postings with their category), what is paid out of
     * ma'aser envelopes, and from which.
     *
     * @return array{income: bool, postings: \Illuminate\Support\Collection<int, Posting>, paid: int, paidFrom: int|null}
     */
    private function maaserForm(): array
    {
        $sign = $this->direction === 'in' ? 1 : -1;
        $total = abs(Money::parse($this->amount) ?? 0);
        $placed = 0;
        foreach ($this->splits as $split) {
            if (! empty($split['envelope_id'])) {
                $placed += Money::parse($split['amount']) ?? 0;
            }
        }

        $categories = Category::query()->with('parent')->get()->keyBy('id');
        $maaserEnvelopes = Envelope::query()->where('is_maaser', true)->pluck('id')->all();
        $postings = collect();
        $paid = [];

        if ($this->entry?->combined_id === null) {
            foreach ($this->splits as $split) {
                if (empty($split['envelope_id'])) {
                    continue;
                }
                $part = $sign * (trim((string) $split['amount']) === '' ? $total - $placed : (Money::parse($split['amount']) ?? 0));
                $category = $categories[(int) $split['category_id']] ?? null;
                if ($category?->kind === CategoryKind::Income) {
                    $posting = new Posting(['amount' => $part]);
                    $posting->setRelation('category', $category);
                    $postings->push($posting);
                }
                if ($part < 0 && in_array((int) $split['envelope_id'], $maaserEnvelopes, true)) {
                    $paid[(int) $split['envelope_id']] = ($paid[(int) $split['envelope_id']] ?? 0) - $part;
                }
            }
        }
        arsort($paid);

        return [
            'income' => $postings->isNotEmpty(),
            'postings' => $postings,
            'paid' => (int) array_sum($paid),
            'paidFrom' => array_key_first($paid),
        ];
    }

    private function mountFresh(): void
    {
        $entry = $this->entry->fresh();
        $saved = $this->saved;
        $this->reset('splits', 'maaser_set_aside', 'cover');
        $this->mount($entry);
        $this->saved = $saved;
    }

    public function delete(): void
    {
        if (! $this->entry || ! $this->entry->kind->isPlacedLikeATransaction()) {
            return;
        }

        Ledger::deleteTransaction($this->entry, keepOut: true);
        $this->dispatch('ledger-changed');
        $this->redirectRoute('transactions', navigate: true);
    }

    public function updatedUpload(): void
    {
        if (! $this->entry || ! $this->entry->kind->isPlacedLikeATransaction()) {
            return;
        }

        $this->validateOnly('upload');
        if (! $this->upload) {
            return;
        }

        $disk = config('finances.files_disk');
        $path = $this->upload->store('entries/'.$this->entry->id, $disk);

        $this->entry->attachments()->create([
            'disk' => $disk,
            'path' => $path,
            'name' => mb_substr($this->upload->getClientOriginalName(), 0, 200),
            'mime' => $this->upload->getMimeType(),
            'size' => $this->upload->getSize(),
        ]);

        $this->reset('upload');
        $this->entry->load('attachments');
    }

    public function removeAttachment(int $id): void
    {
        $attachment = $this->entry?->attachments()->whereKey($id)->first();
        if (! $attachment) {
            return;
        }

        Storage::disk($attachment->disk)->delete($attachment->path);
        $attachment->delete();
        $this->entry->load('attachments');
    }

    /** Pair this transaction with its other side as a transfer, then open it. */
    public function matchWith(int $id): void
    {
        $other = Entry::query()->find($id);
        if (! $this->entry || ! $other) {
            return;
        }

        try {
            $transfer = Ledger::matchTransfer($this->entry, $other);
        } catch (InvalidArgumentException $error) {
            $this->addError('match', $error->getMessage());

            return;
        }

        $this->dispatch('ledger-changed');
        $this->redirectRoute('transfers.show', $transfer, navigate: true);
    }

    public function rendering($view): void
    {
        $view->title(($this->entry ? ($this->entry->payee ?? $this->entry->kind->getLabel()) : 'New transaction').' · Finances');
    }

    public function with(): array
    {
        $sign = $this->direction === 'in' ? 1 : -1;
        $total = Money::parse($this->amount) ?? 0;
        $placed = 0;
        foreach ($this->splits as $split) {
            if (! empty($split['envelope_id'])) {
                $placed += Money::parse($split['amount']) ?? 0;
            }
        }
        $blankSplits = count(array_filter($this->splits, fn ($s) => ! empty($s['envelope_id']) && trim((string) $s['amount']) === ''));

        $categories = Category::query()->whereNull('parent_id')->with('children')->orderBy('name')->get();

        $form = $this->maaserForm();
        $maaser = null;
        if ($form['income']) {
            $figure = Maaser::figure($this->entry ?? new Entry, $form['postings']);
            $taken = $this->entry ? Maaser::taken($this->entry) : 0;
            $maaser = $figure + ['taken' => $taken, 'left' => $figure['due'] - $taken];
        }

        return [
            'maaser' => $maaser,
            'coverable' => $form['paid'],
            'maaserEnvelopes' => Envelope::query()->where('is_maaser', true)->orderBy('name')->get(),
            'setAsides' => $this->entry ? $this->entry->setAsides()->with('postings.envelope')->orderBy('date')->get() : collect(),
            'covers' => $this->entry ? $this->entry->covers()->with('postings.envelope')->orderBy('date')->get() : collect(),
            'accounts' => Account::query()->with('entity')->orderBy('name')->get(),
            'envelopes' => Envelope::query()->orderBy('name')->get(),
            'categories' => $categories->groupBy(fn (Category $c) => $c->kind->value),
            'tags' => Tag::query()->orderBy('name')->get(),
            'left' => $blankSplits > 0 ? 0 : abs($total) - $placed,
            'currency' => Account::query()->whereKey($this->account_id)->first()?->currency?->value,
            'readOnly' => $this->entry && ! $this->entry->kind->isPlacedLikeATransaction(),
            'candidates' => $this->entry?->kind === EntryKind::Transaction && $this->entry->combined_id === null
                ? \App\Support\Transfers::candidatesFor($this->entry)
                : collect(),
        ];
    }
}; ?>

<div class="grid gap-8">
    <header>
        <p class="flex justify-between gap-3 text-xs text-slate"><a href="{{ route('transactions') }}" class="hover:text-ink" wire:navigate>Transactions</a>@if ($entry)<a href="{{ route('todos', ['entry' => $entry->id]) }}" class="hover:text-ink" wire:navigate>Add a to-do</a>@endif</p>
        <h1 class="mt-1">
            @if (! $entry)
                New transaction
            @elseif ($readOnly)
                {{ $entry->kind->getLabel() }}
            @else
                {{ $entry->payee ?? 'Transaction' }}
            @endif
        </h1>
        @if ($entry?->investment)
            <p class="mt-1 text-sm text-slate">{{ $entry->investment_role?->getLabel() }} for <a href="{{ route('investments.show', $entry->investment) }}" class="underline underline-offset-2 hover:text-ink" wire:navigate>{{ $entry->investment->name }}</a>. Unlink it there.</p>
        @elseif ($entry?->loan)
            <p class="mt-1 text-sm text-slate">{{ \App\Support\Ledger::isLoanPayment($entry->loan, $entry->realAmount()) ? 'A payment on' : 'Money for' }} the loan <a href="{{ route('loans.show', $entry->loan) }}" class="underline underline-offset-2 hover:text-ink" wire:navigate>{{ $entry->loan->name }}</a>. Unlink it there.</p>
        @endif
    </header>

    @if ($readOnly)
        @php($posting = $entry->postings->first())
        <section class="rounded-md border border-rule bg-surface p-4">
            <p>
                <x-money :cents="$posting->amount" :currency="$posting->currency" />
                in {{ $posting->account?->name ?? $posting->envelope?->name }}, held on {{ $entry->date->format('M j, Y') }}.
            </p>
            <p class="mt-2 text-sm text-slate">
                Change it on
                @if ($posting->account)
                    <a href="{{ route('accounts.show', $posting->account) }}" class="underline underline-offset-2 hover:text-ink" wire:navigate>the account's page</a>.
                @else
                    <a href="{{ route('envelopes.show', $posting->envelope) }}" class="underline underline-offset-2 hover:text-ink" wire:navigate>the envelope's page</a>.
                @endif
                An opening balance is never income.
            </p>
        </section>
    @else
        <form wire:submit="save" class="grid gap-8">
            <section aria-label="Account side" class="grid gap-4 rounded-md border border-rule bg-surface p-4 sm:grid-cols-2">
                <flux:select wire:model.live="account_id" label="Account">
                    @if ($accounts->isEmpty())
                        <option value="">No accounts yet</option>
                    @endif
                    @foreach ($accounts as $account)
                        <option value="{{ $account->id }}">{{ $account->name }} · {{ $account->currency->value }} · {{ $account->entity->name }}</option>
                    @endforeach
                </flux:select>
                <flux:input wire:model="date" type="date" label="Date" />
                <flux:input wire:model="payee" label="Payee" placeholder="Kroger" autocomplete="off" />
                <div class="grid grid-cols-[auto_1fr] items-end gap-2">
                    <flux:select wire:model.live="direction" label="Direction" aria-label="Direction">
                        <option value="out">Money out</option>
                        <option value="in">Money in</option>
                    </flux:select>
                    <flux:input wire:model.live.debounce.400ms="amount" label="Amount{{ $currency ? ' '.$currency : '' }}" placeholder="84.20" inputmode="decimal" autocomplete="off" class:input="font-mono" />
                </div>
            </section>

            @if ($entry?->combined_id)
            <section aria-labelledby="splits-heading" class="rounded-md border border-rule bg-surface px-4 py-3">
                <h2 id="splits-heading" class="mb-1">Envelopes</h2>
                @if ($entry->combinedLine?->kind === EntryKind::Transfer)
                    <p class="text-sm text-slate">This is one side of <a href="{{ route('transfers.show', $entry->combined_id) }}" class="underline underline-offset-2 hover:text-ink" wire:navigate>a transfer, {{ $entry->combinedLine->payee }}</a>, which leaves the envelopes as they were. Unmatch it there to place it on its own.</p>
                @else
                    <p class="text-sm text-slate">This is part of <a href="{{ route('combined.show', $entry->combined_id) }}" class="underline underline-offset-2 hover:text-ink" wire:navigate>{{ $entry->combinedLine?->payee ?? 'a combined line' }}</a>, which places it. Take it out there to place it on its own.</p>
                @endif
            </section>
            @else
            <section aria-labelledby="splits-heading">
                <div class="mb-2.5 flex flex-wrap items-baseline justify-between gap-3">
                    <h2 id="splits-heading">Envelopes</h2>
                    <p class="text-sm" role="status">
                        @if ($left === 0)
                            <span class="text-ok">✓ All placed</span>
                        @else
                            <span @class(['text-flag' => $left > 0, 'text-alert' => $left < 0])>{{ \App\Support\Money::format(abs($left)) }} {{ $left > 0 ? 'left to place' : 'placed beyond the amount' }}</span>
                        @endif
                    </p>
                </div>

                <div class="grid gap-3">
                    @foreach ($splits as $i => $split)
                        <div class="grid gap-3 rounded-md border border-rule bg-surface p-3 sm:grid-cols-[1fr_8rem_1fr]" wire:key="split-{{ $i }}">
                            <flux:select wire:model.live="splits.{{ $i }}.envelope_id" label="Envelope">
                                <option value="">Not placed yet</option>
                                @foreach ($envelopes as $envelope)
                                    <option value="{{ $envelope->id }}">{{ $envelope->name }}</option>
                                @endforeach
                            </flux:select>
                            <flux:input wire:model.live.debounce.400ms="splits.{{ $i }}.amount" label="Amount" placeholder="{{ count($splits) === 1 ? 'All' : 'The rest' }}" inputmode="decimal" autocomplete="off" class:input="font-mono" />
                            <flux:select wire:model.live="splits.{{ $i }}.category_id" label="Category">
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
                            <div class="sm:col-span-3">
                                <flux:input wire:model="splits.{{ $i }}.description" label="Description" placeholder="What this part was for" autocomplete="off" />
                            </div>
                            @if ($tags->isNotEmpty())
                                <div class="flex flex-wrap items-center gap-1.5 sm:col-span-3" role="group" aria-label="Tags">
                                    <span class="mr-1 text-xs text-slate">Tags</span>
                                    @foreach ($tags as $tag)
                                        @php($on = in_array($tag->id, $split['tags'] ?? [], true))
                                        <button type="button" wire:click="toggleTag({{ $i }}, {{ $tag->id }})" aria-pressed="{{ $on ? 'true' : 'false' }}" @class(['rounded-sm border px-2 py-0.5 text-xs', 'border-signal bg-signal-wash text-ink' => $on, 'border-rule text-slate hover:text-ink' => ! $on])>{{ $tag->name }}</button>
                                    @endforeach
                                </div>
                            @endif
                            @if (count($splits) > 1)
                                <div class="sm:col-span-3">
                                    <button type="button" wire:click="removeSplit({{ $i }})" class="text-xs text-slate underline underline-offset-2 hover:text-ink">Remove this part</button>
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
                <button type="button" wire:click="addSplit" class="mt-3 text-sm text-slate underline underline-offset-2 hover:text-ink">Split across another envelope</button>
                @if ($tags->isEmpty() || $categories->isEmpty())
                    <p class="mt-1 text-xs text-slate">Categories and tags are set up under <a href="{{ route('categories') }}" class="underline underline-offset-2 hover:text-ink" wire:navigate>Categories</a>.</p>
                @endif
            </section>
            @endif

            @if ($maaser || $setAsides->isNotEmpty())
                @include('partials.maaser-income')
            @endif

            @if ($coverable > 0 || $covers->isNotEmpty())
                @include('partials.maaser-cover')
            @endif

            <section aria-labelledby="notes-heading">
                <h2 id="notes-heading" class="mb-2.5">Notes</h2>
                <flux:textarea wire:model="notes" rows="3" aria-label="Notes" placeholder="Anything worth remembering about this one" />
            </section>

            <div class="flex flex-wrap items-center gap-3">
                <flux:button variant="primary" type="submit">{{ $entry ? 'Save' : 'Record transaction' }}</flux:button>
                @if ($saved)
                    <span class="text-sm text-ok" role="status">✓ {{ $saved }}</span>
                @elseif (session('maaser'))
                    <span class="text-sm text-ok" role="status">✓ {{ session('maaser') }}</span>
                @endif
                @if ($entry)
                    <flux:button variant="ghost" class="ml-auto" wire:click="delete" wire:confirm="Delete this transaction?">Delete transaction</flux:button>
                @endif
            </div>
        </form>
    @endif

    @if ($entry && ! $readOnly)
        <section aria-labelledby="files-heading">
            <h2 id="files-heading" class="mb-2.5">Files <span class="ml-1 text-sm font-normal text-slate-soft">{{ $entry->attachments->count() }}</span></h2>
            @if ($entry->attachments->isNotEmpty())
                <ul class="mb-3 overflow-hidden rounded-md border border-rule bg-surface">
                    @foreach ($entry->attachments as $attachment)
                        <li class="flex items-center gap-3 border-b border-rule px-3.5 py-2 last:border-b-0">
                            <a href="{{ route('attachments.show', $attachment) }}" class="min-w-0 flex-1 truncate hover:underline">{{ $attachment->name }}</a>
                            <span class="figure text-slate-soft">{{ number_format($attachment->size / 1024, 0) }} KB</span>
                            <button type="button" wire:click="removeAttachment({{ $attachment->id }})" wire:confirm="Remove {{ $attachment->name }}?" class="text-xs text-slate underline underline-offset-2 hover:text-ink">Remove</button>
                        </li>
                    @endforeach
                </ul>
            @endif
            <label class="inline-flex cursor-pointer items-center gap-2 text-sm text-slate hover:text-ink">
                <input type="file" wire:model="upload" class="text-sm file:mr-3 file:rounded-sm file:border file:border-rule file:bg-surface file:px-2.5 file:py-1 file:text-ink" />
            </label>
            <div wire:loading wire:target="upload" class="mt-1 text-xs text-slate">Linking the file…</div>
            @error('upload')
                <p class="mt-1 text-sm text-alert" role="alert">{{ $message }}</p>
            @enderror
        </section>
    @endif

    @if ($candidates->isNotEmpty())
        <section aria-labelledby="match-heading">
            <h2 id="match-heading" class="mb-1">A transfer?</h2>
            <p class="mb-2.5 text-sm text-slate">If this moved money between two of your accounts, match it with the other side. Neither then touches an envelope, unless you add a move.</p>
            <ul class="overflow-hidden rounded-md border border-rule bg-surface" aria-label="Possible other sides">
                @foreach ($candidates as $candidate)
                    @php($other = $candidate->postings->whereNotNull('account_id')->first())
                    <li class="flex flex-wrap items-center gap-x-3 gap-y-1 border-b border-rule px-3.5 py-2 last:border-b-0" wire:key="candidate-{{ $candidate->id }}">
                        <span class="figure text-slate">{{ $candidate->date->format('M j') }}</span>
                        <span class="min-w-0 flex-1 truncate">{{ $other->account->name }} · {{ $candidate->payee ?? 'No payee' }}</span>
                        <x-money :cents="$other->amount" :currency="$other->currency" :tone="false" />
                        <flux:button size="sm" wire:click="matchWith({{ $candidate->id }})">Match</flux:button>
                    </li>
                @endforeach
            </ul>
            @error('match')
                <p class="mt-1 text-sm text-alert" role="alert">{{ $message }}</p>
            @enderror
        </section>
    @endif
</div>
