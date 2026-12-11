<?php

use App\Models\Account;
use App\Models\Entry;
use App\Models\FileImport;
use App\Support\Import\CsvFile;
use App\Support\Import\Importer;
use App\Support\Import\OfxFile;
use App\Support\Money;
use App\Support\Rules;
use Illuminate\Database\UniqueConstraintViolationException;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

/*
 * Import a file (the I key): a CSV or OFX statement into one account. The
 * file is read and shown before anything is written: how many lines, how
 * many are already here, and what rules will place. A CSV's columns are
 * guessed, can be changed, and are remembered on the account. Nothing is
 * kept of the file itself once its lines are in.
 */
new #[Title('Import a file · Finances')] class extends Component {
    use WithFileUploads;

    public ?int $account_id = null;

    public $upload = null;

    /** @var array<string, mixed> */
    public array $layout = [];

    public ?int $done = null;

    public function mount(): void
    {
        $this->account_id = (int) request()->query('account') ?: Account::query()->orderBy('name')->value('id');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'account_id' => ['required', 'exists:accounts,id'],
            'upload' => ['required', 'file', 'max:5120', 'extensions:csv,txt,ofx,qfx,qbo'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'account_id.required' => 'Pick the account this file is from. Add one under Accounts if there is none.',
            'account_id.exists' => 'Pick the account this file is from. Add one under Accounts if there is none.',
            'upload.required' => 'Choose the file your bank gave you, a CSV or an OFX.',
            'upload.file' => 'That did not arrive as a file. Choose it again.',
            'upload.max' => 'That file is over 5 MB. Export a shorter date range.',
            'upload.extensions' => 'Choose a CSV, OFX, QFX or QBO file. Your bank\'s download page offers one of these.',
        ];
    }

    public function updatedUpload(): void
    {
        $this->done = null;
        $this->resetErrorBag();
        $this->validateOnly('upload');
        $this->pickLayout();
    }

    public function updatedAccountId(): void
    {
        $this->pickLayout();
    }

    /** The account's remembered layout when it fits this file, else a guess. */
    private function pickLayout(): void
    {
        $csv = $this->csv();
        if (! $csv) {
            $this->layout = [];

            return;
        }

        $saved = Account::query()->find($this->account_id)?->csv_layout;
        $fits = is_array($saved) && ($saved['width'] ?? null) === $csv->width();
        $this->layout = $fits ? $saved : $csv->guess() + ['width' => $csv->width()];
    }

    private function text(): ?string
    {
        if (! $this->upload || $this->getErrorBag()->has('upload')) {
            return null;
        }

        return $this->upload->get() ?: null;
    }

    private function csv(): ?CsvFile
    {
        $text = $this->text();

        return $text !== null && ! OfxFile::looksLike($text) ? CsvFile::parse($text) : null;
    }

    /**
     * What the file holds, read with the current layout.
     *
     * @return array{format: string, lines: list<\App\Support\Import\StatementLine>, errors: list<string>, refusal: string|null}|null
     */
    private function reading(?Account $account): ?array
    {
        $text = $this->text();
        if ($text === null || ! $account) {
            return null;
        }

        if (OfxFile::looksLike($text)) {
            $read = OfxFile::read($text);
            $refusal = $read['currency'] && $read['currency'] !== $account->currency->value
                ? "This file is in {$read['currency']}, and {$account->name} is kept in {$account->currency->value}. Pick the {$read['currency']} account it came from."
                : null;

            return ['format' => 'ofx', 'lines' => $read['lines'], 'errors' => $read['errors'], 'refusal' => $refusal];
        }

        $layout = $this->normalLayout();
        if ($layout['date'] === null || ($layout['amount'] === null && $layout['debit'] === null && $layout['credit'] === null)) {
            return ['format' => 'csv', 'lines' => [], 'errors' => [], 'refusal' => 'Pick which column holds the date and which the amount.'];
        }

        $read = CsvFile::parse($text)->read($layout);

        return ['format' => 'csv', 'lines' => $read['lines'], 'errors' => $read['errors'], 'refusal' => null];
    }

    /** Selects hand back strings; the reader wants numbers or null. @return array<string, mixed> */
    private function normalLayout(): array
    {
        $layout = $this->layout;
        foreach (['date', 'payee', 'memo', 'amount', 'debit', 'credit'] as $key) {
            $layout[$key] = isset($layout[$key]) && $layout[$key] !== '' && $layout[$key] !== null ? (int) $layout[$key] : null;
        }
        $layout['header'] = (bool) ($layout['header'] ?? false);
        $layout['flip'] = (bool) ($layout['flip'] ?? false);
        $layout['date_format'] = array_key_exists($layout['date_format'] ?? '', CsvFile::DATE_FORMATS) ? $layout['date_format'] : 'Y-m-d';

        return $layout;
    }

    public function import(): void
    {
        $this->validate();

        $account = Account::findOrFail($this->account_id);
        $reading = $this->reading($account);

        if ($reading === null || $reading['refusal'] !== null) {
            $this->addError('upload', $reading['refusal'] ?? 'Choose the file again.');

            return;
        }

        if ($reading['lines'] === []) {
            $this->addError('upload', 'No transactions were found in this file. Check the columns picked, or export again from your bank.');

            return;
        }

        try {
            $import = Importer::run($account, $this->upload->getClientOriginalName(), $reading['format'], $reading['lines']);
        } catch (UniqueConstraintViolationException) {
            $this->addError('upload', 'These lines arrived a moment ago. Look in Review before importing again.');

            return;
        }

        if ($reading['format'] === 'csv') {
            $account->update(['csv_layout' => $this->normalLayout()]);
        }

        $this->done = $import->id;
        $this->reset('upload', 'layout');
        $this->dispatch('ledger-changed');
    }

    public function takeBack(int $id): void
    {
        $import = FileImport::find($id);
        if (! $import) {
            return;
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($import) {
            $import->entries()->where('kind', \App\Enums\EntryKind::Transaction)->get()->each(fn (Entry $entry) => \App\Support\Ledger::deleteTransaction($entry->fresh()));
            $import->delete();
        });

        if ($this->done === $id) {
            $this->done = null;
        }
        $this->dispatch('ledger-changed');
    }

    public function with(): array
    {
        $account = Account::query()->find($this->account_id);
        $reading = $this->reading($account);
        $preview = [];
        $counts = null;

        if ($reading && $reading['refusal'] === null && $account) {
            $keys = Importer::keys($account, $reading['lines']);
            $existing = Importer::existing($keys);
            $rules = new Rules;
            $new = 0;
            $placed = 0;

            foreach ($reading['lines'] as $i => $line) {
                $here = isset($existing[$keys[$i]]);
                $rule = $here ? null : $rules->for($account, $line->payee, $line->amount);
                $new += $here ? 0 : 1;
                $placed += $rule ? 1 : 0;
                if (count($preview) < 12) {
                    $preview[] = ['line' => $line, 'here' => $here, 'rule' => $rule];
                }
            }

            $counts = ['total' => count($reading['lines']), 'new' => $new, 'here' => count($reading['lines']) - $new, 'placed' => $placed];
        }

        return [
            'accounts' => Account::query()->with('entity')->orderBy('name')->get(),
            'account' => $account,
            'reading' => $reading,
            'preview' => $preview,
            'counts' => $counts,
            'columns' => ($csv = $this->csv()) ? $csv->columnNames((bool) ($this->layout['header'] ?? false)) : [],
            'sample' => $csv?->rows[(int) (bool) ($this->layout['header'] ?? false)] ?? [],
            'result' => $this->done ? FileImport::with('account')->find($this->done) : null,
            'recent' => FileImport::query()->with('account')->latest('id')->limit(8)->get(),
        ];
    }
}; ?>

<div class="grid min-w-0 gap-8 [&>*]:min-w-0">
    <header>
        <h1>Import a file</h1>
        <p class="mt-1 text-sm text-slate">A CSV or OFX statement from your bank. You see every line before it is added, and a line already here is never added twice.</p>
    </header>

    @if ($result)
        <section class="rounded-md border border-rule bg-surface px-4 py-3" role="status">
            <p>
                <span class="text-ok">✓</span>
                Added {{ $result->added }} {{ Str::plural('line', $result->added) }} to {{ $result->account->name }}.
                @if ($result->placed > 0)
                    Rules placed {{ $result->placed }}.
                @endif
                @if ($result->added - $result->placed > 0)
                    {{ $result->added - $result->placed }} {{ $result->added - $result->placed === 1 ? 'waits' : 'wait' }} in <a href="{{ route('review') }}" class="underline underline-offset-2 hover:text-signal" wire:navigate>Review</a>.
                @endif
                @if ($result->skipped > 0)
                    {{ $result->skipped }} {{ $result->skipped === 1 ? 'was' : 'were' }} already here.
                @endif
            </p>
        </section>
    @endif

    <section aria-label="File" class="grid gap-4 rounded-md border border-rule bg-surface p-4 sm:grid-cols-2 [&>*]:min-w-0">
        <flux:select wire:model.live="account_id" label="Into account">
            @if ($accounts->isEmpty())
                <option value="">No accounts yet</option>
            @endif
            @foreach ($accounts as $a)
                <option value="{{ $a->id }}">{{ $a->name }} · {{ $a->currency->value }} · {{ $a->entity->name }}</option>
            @endforeach
        </flux:select>
        <div>
            <flux:label for="import-file">File</flux:label>
            <input id="import-file" type="file" wire:model="upload" accept=".csv,.txt,.ofx,.qfx,.qbo" class="mt-2 block w-full text-sm text-slate file:mr-3 file:rounded-sm file:border file:border-rule file:bg-surface file:px-2.5 file:py-1 file:text-ink" />
            <div wire:loading wire:target="upload" class="mt-1 text-xs text-slate">Reading the file…</div>
            @error('upload')
                <p class="mt-1 text-sm text-alert" role="alert">{{ $message }}</p>
            @enderror
            @error('account_id')
                <p class="mt-1 text-sm text-alert" role="alert">{{ $message }}</p>
            @enderror
        </div>
    </section>

    @if ($columns !== [])
        <section aria-labelledby="columns-heading">
            <h2 id="columns-heading" class="mb-1">Columns</h2>
            <p class="mb-2.5 text-sm text-slate">Guessed from the file. Change any that are wrong; {{ $account?->name ?? 'the account' }} remembers them for next time.</p>
            <div class="grid gap-4 rounded-md border border-rule bg-surface p-4 sm:grid-cols-3 [&>*]:min-w-0">
                @php($pick = function ($i) use ($columns, $sample) { return $columns[$i].(isset($sample[$i]) && $sample[$i] !== '' && $sample[$i] !== $columns[$i] ? ' · '.Str::limit($sample[$i], 24) : ''); })
                <flux:select wire:model.live="layout.date" label="Date">
                    <option value="">None</option>
                    @foreach ($columns as $i => $name)
                        <option value="{{ $i }}">{{ $pick($i) }}</option>
                    @endforeach
                </flux:select>
                <flux:select wire:model.live="layout.date_format" label="Dates are written">
                    @foreach (\App\Support\Import\CsvFile::DATE_FORMATS as $format => $example)
                        <option value="{{ $format }}">{{ $example }}</option>
                    @endforeach
                </flux:select>
                <flux:select wire:model.live="layout.payee" label="Payee">
                    <option value="">None</option>
                    @foreach ($columns as $i => $name)
                        <option value="{{ $i }}">{{ $pick($i) }}</option>
                    @endforeach
                </flux:select>
                <flux:select wire:model.live="layout.amount" label="Amount">
                    <option value="">Money out and in apart</option>
                    @foreach ($columns as $i => $name)
                        <option value="{{ $i }}">{{ $pick($i) }}</option>
                    @endforeach
                </flux:select>
                @if (($layout['amount'] ?? null) === null || $layout['amount'] === '')
                    <flux:select wire:model.live="layout.debit" label="Money out">
                        <option value="">None</option>
                        @foreach ($columns as $i => $name)
                            <option value="{{ $i }}">{{ $pick($i) }}</option>
                        @endforeach
                    </flux:select>
                    <flux:select wire:model.live="layout.credit" label="Money in">
                        <option value="">None</option>
                        @foreach ($columns as $i => $name)
                            <option value="{{ $i }}">{{ $pick($i) }}</option>
                        @endforeach
                    </flux:select>
                @endif
                <div class="flex flex-col gap-2 sm:col-span-3">
                    <flux:checkbox wire:model.live="layout.header" label="The first row names the columns" />
                    <flux:checkbox wire:model.live="layout.flip" label="Purchases are written as positive (some card files do this)" />
                </div>
            </div>
        </section>
    @endif

    @if ($reading)
        <section aria-labelledby="preview-heading">
            @if ($reading['refusal'])
                <p class="rounded-md border border-flag bg-flag-wash px-3.5 py-2.5 text-flag" role="alert">{{ $reading['refusal'] }}</p>
            @else
                <div class="mb-2.5 flex flex-wrap items-baseline justify-between gap-3">
                    <h2 id="preview-heading">In this file <span class="ml-1 text-sm font-normal text-slate-soft">{{ $counts['total'] }}</span></h2>
                    <p class="text-sm text-slate">
                        {{ $counts['new'] }} new
                        @if ($counts['here'] > 0) · {{ $counts['here'] }} already here @endif
                        @if ($counts['new'] > 0) · rules place {{ $counts['placed'] }} @endif
                    </p>
                </div>

                @if ($preview !== [])
                    <div class="overflow-hidden rounded-md border border-rule bg-surface">
                        <table class="w-full">
                            <thead>
                                <tr class="border-b border-rule text-xs text-slate">
                                    <th scope="col" class="px-3.5 py-2 text-left font-medium">Date</th>
                                    <th scope="col" class="px-3.5 py-2 text-left font-medium">Payee</th>
                                    <th scope="col" class="hidden px-3.5 py-2 text-left font-medium desk:table-cell">Goes to</th>
                                    <th scope="col" class="px-3.5 py-2 text-right font-medium">Amount {{ $account->currency->value }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($preview as $row)
                                    <tr @class(['border-b border-rule last:border-b-0', 'text-slate-soft' => $row['here']])>
                                        <td class="figure whitespace-nowrap px-3.5 py-2">{{ $row['line']->date->format('M j') }}</td>
                                        <td class="px-3.5 py-2">
                                            <span class="block max-w-[28ch] truncate desk:max-w-none">{{ $row['rule']?->payee ?: ($row['line']->payee ?? 'No payee') }}</span>
                                            <span class="block text-xs text-slate desk:hidden">@if ($row['here']) Already here @elseif ($row['rule']) {{ $row['rule']->envelope->name }} @else Review @endif</span>
                                        </td>
                                        <td class="hidden px-3.5 py-2 desk:table-cell">
                                            @if ($row['here'])
                                                Already here
                                            @elseif ($row['rule'])
                                                <span class="text-slate">{{ $row['rule']->envelope->name }}</span>
                                            @else
                                                <span class="text-flag">Review</span>
                                            @endif
                                        </td>
                                        <td class="px-3.5 py-2 text-right"><x-money :cents="$row['line']->amount" :tone="false" /></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @if ($counts['total'] > count($preview))
                        <p class="mt-1.5 text-xs text-slate">and {{ $counts['total'] - count($preview) }} more</p>
                    @endif
                @endif

                @foreach (array_slice($reading['errors'], 0, 5) as $error)
                    <p class="mt-1.5 text-sm text-flag">{{ $error }}</p>
                @endforeach
                @if (count($reading['errors']) > 5)
                    <p class="mt-1.5 text-sm text-flag">{{ count($reading['errors']) - 5 }} more rows could not be read.</p>
                @endif

                <div class="mt-4 flex flex-wrap items-center gap-3">
                    @if ($counts['new'] > 0)
                        <flux:button variant="primary" wire:click="import" wire:loading.attr="disabled" wire:target="import">Add {{ $counts['new'] }} to {{ $account->name }}</flux:button>
                    @elseif ($counts['total'] > 0)
                        <p class="text-sm text-slate">Every line in this file is already here.</p>
                    @endif
                </div>
            @endif
        </section>
    @endif

    @if ($recent->isNotEmpty())
        <section aria-labelledby="recent-heading">
            <h2 id="recent-heading" class="mb-2.5">Recent imports</h2>
            <ul class="overflow-hidden rounded-md border border-rule bg-surface">
                @foreach ($recent as $past)
                    <li class="flex flex-wrap items-baseline gap-x-3 gap-y-1 border-b border-rule px-3.5 py-2 last:border-b-0" wire:key="import-{{ $past->id }}">
                        <span class="figure text-slate">{{ $past->created_at->timezone(config('finances.timezone'))->format('M j') }}</span>
                        <span class="min-w-0 flex-1 truncate">{{ $past->name }} <span class="text-sm text-slate">· {{ $past->account->name }}</span></span>
                        <span class="text-sm text-slate">{{ $past->added }} added · {{ $past->placed }} by rules</span>
                        @if ($past->added > 0)
                            <button type="button" wire:click="takeBack({{ $past->id }})" wire:confirm="Take back the {{ $past->added }} lines {{ $past->name }} added? Anything done to them since goes too." class="text-xs text-slate underline underline-offset-2 hover:text-ink">Take back</button>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
