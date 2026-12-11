{{-- The accounts rail (.specs/design.md, Components): every account's
     balance, always in view. Grouped by entity, totals per currency at the
     foot on --surface-2, then when the bank feeds last synced. It is empty
     until accounts exist; the accounts part fills it from here. --}}
<aside aria-labelledby="rail-heading" class="border-t border-rule bg-surface px-4 py-4 desk:col-start-2 desk:px-8 wide:col-start-3 wide:border-l wide:border-t-0 wide:px-5">
    <div class="wide:sticky wide:top-4">
        <h2 id="rail-heading" class="mb-2">Accounts</h2>
        <p class="text-slate">No accounts yet.</p>
        <p class="mt-1 text-xs text-slate">Each account you add shows here with its balance.</p>
    </div>
</aside>
