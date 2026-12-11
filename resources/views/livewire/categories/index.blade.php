<?php

use App\Enums\CategoryKind;
use App\Models\Category;
use App\Models\Posting;
use App\Models\Tag;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/*
 * The lists a transaction's parts are picked from: income and expense
 * categories, one level of subcategories, and tags. Picked, never typed, so
 * reports add up.
 */
new #[Title('Categories · Finances')] class extends Component {
    public string $name = '';

    public string $kind = 'expense';

    public ?int $parent_id = null;

    public string $tag = '';

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => [
                'required', 'string', 'max:100',
                new \App\Rules\UniqueName('categories', 'That category is already there.', scope: fn ($q) => $this->parent_id ? $q->where('parent_id', $this->parent_id) : $q->whereNull('parent_id')),
            ],
            'kind' => ['required', Rule::enum(CategoryKind::class)],
            'parent_id' => ['nullable', Rule::exists('categories', 'id')->whereNull('parent_id')],
            'tag' => ['required', 'string', 'max:60', new \App\Rules\UniqueName('tags', 'That tag is already there.')],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'Name the category, such as Groceries.',
            'name.max' => 'Keep the name to 100 characters.',
            'tag.max' => 'Keep the tag to 60 characters.',
            'name.unique' => 'That category is already there.',
            'parent_id.exists' => 'Put a subcategory under a top category.',
            'tag.required' => 'Name the tag, such as Pesach.',
            'tag.unique' => 'That tag is already there.',
        ];
    }

    public function addCategory(): void
    {
        $this->name = \App\Support\Name::clean($this->name);
        $this->validate(array_intersect_key($this->rules(), array_flip(['name', 'kind', 'parent_id'])));

        // A subcategory is the same kind as the category it sits under.
        $kind = $this->parent_id ? Category::find($this->parent_id)->kind : $this->kind;

        Category::create(['name' => trim($this->name), 'kind' => $kind, 'parent_id' => $this->parent_id ?: null]);
        $this->reset('name');
    }

    public function deleteCategory(int $id): void
    {
        $category = Category::with('children')->find($id);
        if (! $category) {
            return;
        }

        $ids = $category->children->pluck('id')->push($category->id);
        if (Posting::query()->whereIn('category_id', $ids)->exists()) {
            $this->addError('category-'.$id, 'Transactions use this category. Change them first.');

            return;
        }

        Category::query()->whereIn('parent_id', [$category->id])->delete();
        $category->delete();
    }

    public function addTag(): void
    {
        $this->tag = \App\Support\Name::clean($this->tag);
        $this->validate(array_intersect_key($this->rules(), array_flip(['tag'])));

        Tag::create(['name' => trim($this->tag)]);
        $this->reset('tag');
    }

    public function deleteTag(int $id): void
    {
        $tag = Tag::query()->withCount('postings')->find($id);
        if ($tag?->postings_count > 0) {
            $this->addError('tag-delete', "{$tag->name} is on {$tag->postings_count} ".str('split')->plural($tag->postings_count).'. Take it off them first.');

            return;
        }

        $tag?->delete();
    }

    public function with(): array
    {
        $tops = Category::query()->whereNull('parent_id')->with('children')->orderBy('name')->get();

        return [
            'groups' => collect(CategoryKind::cases())->mapWithKeys(fn (CategoryKind $k) => [$k->value => $tops->where('kind', $k)]),
            'tops' => $tops,
            'tags' => Tag::query()->withCount('postings')->orderBy('name')->get(),
        ];
    }
}; ?>

<div class="grid gap-8">
    <header>
        <p class="text-xs text-slate"><a href="{{ route('transactions') }}" class="hover:text-ink" wire:navigate>Transactions</a></p>
        <h1 class="mt-1">Categories and tags</h1>
    </header>

    <div class="grid gap-6 sm:grid-cols-2">
        @foreach ($groups as $kind => $categories)
            <section aria-labelledby="kind-{{ $kind }}">
                <h2 id="kind-{{ $kind }}" class="mb-2.5">{{ ucfirst($kind) }} <span class="ml-1 text-sm font-normal text-slate-soft">{{ $categories->count() }}</span></h2>
                @if ($categories->isEmpty())
                    <p class="rounded-md border border-rule bg-surface px-3.5 py-2.5 text-slate">None yet. Add one below.</p>
                @else
                    <ul class="overflow-hidden rounded-md border border-rule bg-surface">
                        @foreach ($categories as $category)
                            <li class="border-b border-rule px-3.5 py-2 last:border-b-0">
                                <div class="flex items-baseline justify-between gap-2">
                                    <span>{{ $category->name }}</span>
                                    <button type="button" wire:click="deleteCategory({{ $category->id }})" wire:confirm="Delete {{ $category->name }}{{ $category->children->isNotEmpty() ? ' and its subcategories' : '' }}?" class="text-xs text-slate underline-offset-2 hover:text-ink hover:underline">Delete</button>
                                </div>
                                @error('category-'.$category->id)
                                    <p class="text-xs text-alert" role="alert">{{ $message }}</p>
                                @enderror
                                @if ($category->children->isNotEmpty())
                                    <ul class="mt-1 border-l border-rule pl-3">
                                        @foreach ($category->children as $child)
                                            <li class="flex items-baseline justify-between gap-2 py-0.5 text-slate">
                                                <span>{{ $child->name }}</span>
                                                <button type="button" wire:click="deleteCategory({{ $child->id }})" wire:confirm="Delete {{ $child->name }}?" class="text-xs underline-offset-2 hover:text-ink hover:underline">Delete</button>
                                            </li>
                                            @error('category-'.$child->id)
                                                <li class="text-xs text-alert" role="alert">{{ $message }}</li>
                                            @enderror
                                        @endforeach
                                    </ul>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        @endforeach
    </div>

    <section aria-labelledby="new-category" class="rounded-md border border-rule bg-surface p-4">
        <h2 id="new-category" class="mb-4">New category</h2>
        <form wire:submit="addCategory" class="grid gap-4 sm:grid-cols-3">
            <flux:input wire:model="name" label="Name" placeholder="Groceries" autocomplete="off" />
            <flux:select wire:model.live="parent_id" label="Under">
                <option value="">Nothing: a top category</option>
                @foreach ($tops as $top)
                    <option value="{{ $top->id }}">{{ $top->name }} ({{ $top->kind->getLabel() }})</option>
                @endforeach
            </flux:select>
            @if (! $parent_id)
                <flux:select wire:model="kind" label="Kind">
                    @foreach (\App\Enums\CategoryKind::cases() as $case)
                        <option value="{{ $case->value }}">{{ $case->getLabel() }}</option>
                    @endforeach
                </flux:select>
            @endif
            <div class="sm:col-span-3"><flux:button variant="primary" type="submit">Add category</flux:button></div>
        </form>
    </section>

    <section aria-labelledby="tags-heading">
        <h2 id="tags-heading" class="mb-2.5">Tags <span class="ml-1 text-sm font-normal text-slate-soft">{{ $tags->count() }}</span></h2>
        @if ($tags->isNotEmpty())
            <ul class="mb-4 flex flex-wrap gap-2">
                @foreach ($tags as $t)
                    <li class="flex items-center gap-2 rounded-sm border border-rule bg-surface px-2.5 py-1 text-sm">
                        {{ $t->name }}
                        <span class="figure text-slate-soft">{{ $t->postings_count }}</span>
                        <button type="button" wire:click="deleteTag({{ $t->id }})" wire:confirm="Delete the tag {{ $t->name }}?" class="text-xs text-slate hover:text-ink" aria-label="Delete {{ $t->name }}">×</button>
                    </li>
                @endforeach
            </ul>
        @endif
        @error('tag-delete')
            <p class="mb-3 text-sm text-alert" role="alert">{{ $message }}</p>
        @enderror
        <form wire:submit="addTag" class="flex flex-wrap items-end gap-3">
            <div class="min-w-48 flex-1"><flux:input wire:model="tag" label="New tag" placeholder="Pesach" autocomplete="off" /></div>
            <flux:button type="submit">Add tag</flux:button>
        </form>
    </section>
</div>
