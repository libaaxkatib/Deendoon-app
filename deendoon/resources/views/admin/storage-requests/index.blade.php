@extends('admin.layout')

@section('content')
    @php
        $statusTone = [
            'pending' => 'bg-deendoon-warning/10 text-amber-700',
            'active' => 'bg-deendoon-success/10 text-emerald-700',
            'rejected' => 'bg-deendoon-danger/10 text-red-700',
            'cancelled' => 'bg-slate-100 text-slate-500',
            'expired' => 'bg-slate-100 text-slate-500',
        ];
        $filtered = request()->filled('search') || request()->filled('package') || request()->filled('status');
    @endphp

    @if ($errors->any())
        <div class="mb-4 rounded-lg border border-deendoon-danger/30 bg-deendoon-danger/10 px-4 py-3 text-sm text-red-700">
            {{ $errors->first() }}
        </div>
    @endif

    <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <form method="GET" action="{{ route('admin.storage-requests.index') }}" class="flex flex-1 flex-wrap gap-2">
            <input type="text" name="search" value="{{ request('search') }}" placeholder="Search business name..."
                   class="min-w-[220px] flex-1 rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-deendoon-teal focus:outline-none focus:ring-1 focus:ring-deendoon-teal">
            <select name="status" aria-label="Status" class="rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-deendoon-teal focus:outline-none focus:ring-1 focus:ring-deendoon-teal">
                @foreach ($storageAddonStatuses as $value => $label)
                    <option value="{{ $value }}" @selected($statusFilter === $value)>{{ $label }}</option>
                @endforeach
                <option value="all" @selected($statusFilter === 'all')>All statuses</option>
            </select>
            <select name="package" aria-label="Package" class="rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-deendoon-teal focus:outline-none focus:ring-1 focus:ring-deendoon-teal">
                <option value="">All packages</option>
                @foreach ($packages as $package)
                    <option value="{{ $package }}" @selected(request('package') === $package)>{{ strtoupper($package) }}</option>
                @endforeach
            </select>
            <button type="submit" class="rounded-lg bg-deendoon-teal px-4 py-2 text-sm font-semibold text-white hover:bg-deendoon-teal-dark">
                Filter
            </button>
            @if ($filtered)
                <a href="{{ route('admin.storage-requests.index') }}" class="rounded-lg px-4 py-2 text-sm font-medium text-slate-500 hover:text-slate-700">Clear</a>
            @endif
        </form>
        <p class="text-sm text-slate-500">
            <span class="font-semibold text-slate-700">{{ $pendingCount }}</span> pending {{ $pendingCount === 1 ? 'request' : 'requests' }}
        </p>
    </div>

    <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white">
        <table class="min-w-full divide-y divide-slate-200 text-sm">
            <thead class="bg-slate-50">
                <tr class="text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
                    <th class="px-4 py-3">Business</th>
                    <th class="px-4 py-3">Base Plan</th>
                    <th class="px-4 py-3">Active Add-ons</th>
                    <th class="px-4 py-3">Current Allowance</th>
                    <th class="px-4 py-3">Requested</th>
                    <th class="px-4 py-3">Payment Reference</th>
                    <th class="px-4 py-3">Date</th>
                    <th class="px-4 py-3">Status</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse ($requests as $addon)
                    @php($allowance = $allowances[$addon->id])
                    <tr class="hover:bg-slate-50">
                        <td class="px-4 py-3 font-medium text-slate-800">
                            <a href="{{ route('admin.subscriptions.show', $addon->tenant_id) }}" class="hover:underline">{{ $addon->tenant?->business_name ?? '—' }}</a>
                        </td>
                        <td class="px-4 py-3 text-slate-600">{{ $allowance['base_gb'] === null ? 'No plan' : $allowance['base_gb'].' GB' }}</td>
                        <td class="px-4 py-3 text-slate-600">{{ $allowance['addon_gb'] }} GB</td>
                        <td class="px-4 py-3 font-medium text-slate-700">{{ $allowance['total_gb'] === null ? '—' : $allowance['total_gb'].' GB' }}</td>
                        <td class="px-4 py-3 text-slate-800">
                            <span class="font-medium">+ {{ $addon->storage_size }} GB</span>
                            <span class="ml-1 text-xs text-slate-400">{{ strtoupper($addon->storage_package) }}</span>
                        </td>
                        <td class="px-4 py-3 text-slate-600">{{ $addon->payment_reference ?? '—' }}</td>
                        <td class="px-4 py-3 text-slate-500">{{ $addon->created_at?->format('M j, Y') }}</td>
                        <td class="px-4 py-3">
                            <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium {{ $statusTone[$addon->status] ?? 'bg-slate-100 text-slate-500' }}">
                                {{ $storageAddonStatuses[$addon->status] ?? ucfirst($addon->status) }}
                            </span>
                        </td>
                        <td class="whitespace-nowrap px-4 py-3 text-right">
                            @if ($addon->status === 'pending')
                                <button type="button" onclick="document.getElementById('approve-storage-addon-dialog-{{ $addon->id }}').showModal()"
                                        class="mr-2 text-xs font-semibold text-deendoon-success hover:underline">Approve</button>
                                <button type="button" onclick="document.getElementById('reject-storage-addon-dialog-{{ $addon->id }}').showModal()"
                                        class="mr-3 text-xs font-semibold text-deendoon-danger hover:underline">Reject</button>
                            @endif
                            <a href="{{ route('admin.subscriptions.show', $addon->tenant_id) }}" class="text-sm font-medium text-deendoon-teal hover:underline">View</a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="9" class="px-4 py-8 text-center text-slate-400">
                            {{ $filtered ? 'No storage requests match your filters.' : 'No pending storage requests.' }}
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">
        {{ $requests->links() }}
    </div>

    @foreach ($requests as $addon)
        @if ($addon->status === 'pending')
            @include('admin.subscriptions.partials.storage-addon-dialogs', [
                'addon' => $addon,
                'tenant' => $addon->tenant,
                'allowance' => $allowances[$addon->id],
                'reasons' => $storageAddonRejectionReasons,
                'redirectTo' => 'storage-requests',
            ])
        @endif
    @endforeach
@endsection
