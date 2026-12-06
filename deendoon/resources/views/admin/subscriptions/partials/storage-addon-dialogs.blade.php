{{--
    Approve / Reject dialogs for ONE pending Storage Add-on, shared by the
    per-business Subscription page and the Storage Requests queue. Both
    forms post to the existing approve/reject routes; the add-on is
    activated/rejected by StorageAddonService, not by this view.

    Expects: $addon (pending StorageAddon), $tenant, $allowance (the
    StorageAddonService::allowanceBreakdown() array), $reasons (rejection
    reasons), optional $redirectTo ('storage-requests' to return to the queue).
--}}
@php
    $currentGb = $allowance['total_gb'];
    $newTotalGb = $currentGb === null ? null : $currentGb + $addon->storage_size;
@endphp

<dialog id="approve-storage-addon-dialog-{{ $addon->id }}" class="m-auto w-full max-w-md rounded-xl border border-slate-200 p-0 backdrop:bg-slate-900/50">
    <form method="POST" action="{{ route('admin.subscriptions.storage-addons.approve', $addon) }}" class="p-6">
        @csrf
        @isset($redirectTo)
            <input type="hidden" name="redirect_to" value="{{ $redirectTo }}">
        @endisset
        <h3 class="text-lg font-bold text-slate-800">Approve this Storage Add-on?</h3>
        <p class="mt-1 text-sm text-slate-500">{{ $tenant->business_name }}</p>

        <dl class="mt-4 divide-y divide-slate-100 rounded-lg border border-slate-200 text-sm">
            <div class="flex items-center justify-between px-4 py-2.5">
                <dt class="text-slate-500">Current allowance</dt>
                <dd class="font-medium text-slate-800">{{ $currentGb === null ? 'No plan' : $currentGb.' GB' }}</dd>
            </div>
            <div class="flex items-center justify-between px-4 py-2.5">
                <dt class="text-slate-500">Requested add-on ({{ strtoupper($addon->storage_package) }})</dt>
                <dd class="font-medium text-slate-800">+ {{ $addon->storage_size }} GB</dd>
            </div>
            <div class="flex items-center justify-between bg-slate-50 px-4 py-2.5">
                <dt class="font-semibold text-slate-700">New total allowance</dt>
                <dd class="font-bold text-deendoon-teal-dark">{{ $newTotalGb === null ? '—' : $newTotalGb.' GB' }}</dd>
            </div>
        </dl>
        @if ($currentGb === null)
            <p class="mt-2 text-xs text-amber-700">This business has no subscription plan, so its allowance cannot be calculated.</p>
        @endif
        <p class="mt-3 text-xs text-slate-400">Payment reference: {{ $addon->payment_reference ?? '—' }}</p>
        <p class="mt-3 text-sm text-slate-500">This immediately activates the add-on. The Business Owner will be notified.</p>

        <div class="mt-5 flex justify-end gap-3">
            <button type="button" onclick="document.getElementById('approve-storage-addon-dialog-{{ $addon->id }}').close()"
                    class="rounded-lg px-4 py-2 text-sm font-medium text-slate-500 hover:text-slate-700">Cancel</button>
            <button type="submit" class="rounded-lg bg-deendoon-success px-4 py-2 text-sm font-semibold text-white hover:opacity-90">Confirm Approve</button>
        </div>
    </form>
</dialog>

<dialog id="reject-storage-addon-dialog-{{ $addon->id }}" class="m-auto w-full max-w-sm rounded-xl border border-slate-200 p-0 backdrop:bg-slate-900/50">
    <form method="POST" action="{{ route('admin.subscriptions.storage-addons.reject', $addon) }}" class="p-6">
        @csrf
        @isset($redirectTo)
            <input type="hidden" name="redirect_to" value="{{ $redirectTo }}">
        @endisset
        <h3 class="text-lg font-bold text-slate-800">Reject this Storage Add-on request?</h3>
        <p class="mt-2 text-sm text-slate-500">Select at least one reason. The Business Owner will be notified.</p>
        <fieldset class="mt-4 space-y-2">
            @foreach ($reasons as $reason)
                <label class="flex items-center gap-2 text-sm text-slate-700">
                    <input type="checkbox" name="reasons[]" value="{{ $reason->value_label }}" class="rounded border-slate-300 text-deendoon-teal focus:ring-deendoon-teal">
                    {{ $reason->value_label }}
                </label>
            @endforeach
        </fieldset>
        <label for="storage-addon-notes-{{ $addon->id }}" class="mt-4 block text-sm font-medium text-slate-700">Additional comment (optional)</label>
        <textarea name="notes" id="storage-addon-notes-{{ $addon->id }}" rows="3" maxlength="2000"
                  class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-deendoon-teal focus:outline-none focus:ring-1 focus:ring-deendoon-teal"></textarea>
        <div class="mt-5 flex justify-end gap-3">
            <button type="button" onclick="document.getElementById('reject-storage-addon-dialog-{{ $addon->id }}').close()"
                    class="rounded-lg px-4 py-2 text-sm font-medium text-slate-500 hover:text-slate-700">Cancel</button>
            <button type="submit" class="rounded-lg bg-deendoon-danger px-4 py-2 text-sm font-semibold text-white hover:opacity-90">Confirm Reject</button>
        </div>
    </form>
</dialog>
