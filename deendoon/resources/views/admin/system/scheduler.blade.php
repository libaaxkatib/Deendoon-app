@extends('admin.layout')

@section('content')
    @include('admin.system.partials.subnav')

    @if ($tablesMissing)
        <div class="mb-4 rounded-lg border border-deendoon-warning/30 bg-deendoon-warning/10 px-4 py-3 text-sm text-amber-700">
            The scheduler history tables are not installed yet, so last-run results cannot be shown. Run <code class="rounded bg-white/60 px-1">php artisan migrate --force</code> as part of the deployment.
        </div>
    @endif

    @unless ($cacheShared)
        <div class="mb-4 rounded-lg border border-deendoon-warning/30 bg-deendoon-warning/10 px-4 py-3 text-sm text-amber-700">
            The cache store <strong>{{ $cacheStore }}</strong> is not shared between services, so the scheduler's heartbeat and its one-server locks cannot work across them. Use <code class="rounded bg-white/60 px-1">CACHE_STORE=database</code> or <code class="rounded bg-white/60 px-1">redis</code>.
        </div>
    @endunless

    @unless ($coreEnabled)
        <div class="mb-4 rounded-lg border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-600">
            <strong>Backup-only mode.</strong> The customer-facing scheduled jobs (reminders, trial and subscription expiry, notification and recycle-bin cleanup) are switched off (<code class="rounded bg-white px-1">CORE_SCHEDULER_ENABLED=false</code>) and are not scheduled anywhere. Only the backup jobs are listed, and the heartbeat below is the backup scheduler's.
        </div>
    @endunless

    @if ($heartbeatHealthy)
        <div class="mb-4 rounded-lg border border-deendoon-success/30 bg-deendoon-success/10 px-4 py-3 text-sm text-emerald-700">
            {{ $coreEnabled ? 'Scheduler' : 'Backup scheduler' }} is running — last heartbeat {{ $heartbeatAgeMinutes }} {{ $heartbeatAgeMinutes === 1 ? 'minute' : 'minutes' }} ago.
        </div>
    @else
        <div class="mb-4 rounded-lg border border-deendoon-danger/30 bg-deendoon-danger/10 px-4 py-3 text-sm text-red-700">
            @if ($heartbeat === null)
                No {{ $coreEnabled ? 'scheduler' : 'backup scheduler' }} heartbeat has been recorded — nothing is running <code class="rounded bg-white/60 px-1">php artisan schedule:work</code>, so the jobs below are not being executed.
            @else
                The {{ $coreEnabled ? 'scheduler' : 'backup scheduler' }} has been silent for {{ $heartbeatAgeMinutes }} minutes — it appears to have stopped, so the jobs below are not being executed.
            @endif
        </div>
    @endif

    <div class="rounded-xl border border-slate-200 bg-white p-6">
        <h3 class="mb-2 text-sm font-semibold text-slate-700">Scheduler / Automated Jobs</h3>
        <p class="mb-4 text-xs text-slate-400">
            Registered directly from Laravel's own scheduler (<code class="rounded bg-slate-100 px-1 py-0.5">bootstrap/app.php</code>) — this list reflects what is actually wired, not a static description.
        </p>
        <div class="overflow-x-auto rounded-lg border border-slate-200">
            <table class="min-w-full divide-y divide-slate-200 text-sm">
                <thead class="bg-slate-50">
                    <tr class="text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
                        <th class="px-4 py-3">Command</th>
                        <th class="px-4 py-3">Schedule (cron expression)</th>
                        <th class="px-4 py-3">Last run</th>
                        <th class="px-4 py-3">Result</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($events as $event)
                        @php($run = $event['last_run'])
                        <tr>
                            <td class="px-4 py-3 font-medium text-slate-800">{{ $event['command'] }}</td>
                            <td class="px-4 py-3 text-slate-600">
                                <code class="rounded bg-slate-100 px-1.5 py-0.5 text-xs">{{ $event['expression'] }}</code>
                            </td>
                            <td class="px-4 py-3 text-slate-500">{{ $run?->started_at?->format('M j, Y H:i') ?? 'Never' }}</td>
                            <td class="px-4 py-3">
                                @if ($run === null)
                                    <span class="text-slate-400">—</span>
                                @elseif ($run->status === 'success')
                                    <span class="inline-flex items-center rounded-full bg-deendoon-success/10 px-2.5 py-0.5 text-xs font-medium text-emerald-700">Succeeded</span>
                                @elseif ($run->status === 'failed')
                                    <span class="inline-flex items-center rounded-full bg-deendoon-danger/10 px-2.5 py-0.5 text-xs font-medium text-red-700" title="{{ $run->error }}">Failed</span>
                                @else
                                    <span class="inline-flex items-center rounded-full bg-deendoon-warning/10 px-2.5 py-0.5 text-xs font-medium text-amber-700">Running</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="px-4 py-8 text-center text-slate-400">No scheduled jobs are registered.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <p class="mt-4 text-xs text-slate-400">
            Needs one always-on process running <code class="rounded bg-slate-100 px-1 py-0.5">php artisan schedule:work</code> (a dedicated service); the banner above reports whether it is alive. Each job runs once per tick even if two schedulers are started, and failures are recorded here.
        </p>
    </div>

    @if (count($backupRuns) > 0)
        <div class="mt-6 rounded-xl border border-slate-200 bg-white p-6">
            <h3 class="mb-2 text-sm font-semibold text-slate-700">Backups</h3>
            <p class="mb-4 text-xs text-slate-400">The latest run of each backup job. A warning (for example the mass-deletion guard) needs a person to investigate it.</p>
            <div class="overflow-x-auto rounded-lg border border-slate-200">
                <table class="min-w-full divide-y divide-slate-200 text-sm">
                    <thead class="bg-slate-50">
                        <tr class="text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
                            <th class="px-4 py-3">Job</th>
                            <th class="px-4 py-3">Last run</th>
                            <th class="px-4 py-3">Result</th>
                            <th class="px-4 py-3">Needs attention</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($backupRuns as $entry)
                            @php($run = $entry['run'])
                            <tr>
                                <td class="px-4 py-3 font-medium text-slate-800">{{ $entry['type'] }}</td>
                                <td class="px-4 py-3 text-slate-500">{{ $run?->started_at?->format('M j, Y H:i') ?? 'Never' }}</td>
                                <td class="px-4 py-3">
                                    @if ($run === null)
                                        <span class="text-slate-400">—</span>
                                    @elseif ($run->status === 'success' && count($entry['warnings']) === 0)
                                        <span class="inline-flex items-center rounded-full bg-deendoon-success/10 px-2.5 py-0.5 text-xs font-medium text-emerald-700">Succeeded</span>
                                    @elseif ($run->status === 'success')
                                        <span class="inline-flex items-center rounded-full bg-deendoon-warning/10 px-2.5 py-0.5 text-xs font-medium text-amber-700">Warning</span>
                                    @elseif ($run->status === 'failed')
                                        <span class="inline-flex items-center rounded-full bg-deendoon-danger/10 px-2.5 py-0.5 text-xs font-medium text-red-700">Failed</span>
                                    @else
                                        <span class="inline-flex items-center rounded-full bg-deendoon-warning/10 px-2.5 py-0.5 text-xs font-medium text-amber-700">Running</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 text-xs text-slate-600">
                                    @if ($run?->status === 'failed')
                                        {{ \Illuminate\Support\Str::limit((string) $run->error, 200) }}
                                    @else
                                        @foreach ($entry['warnings'] as $warning)
                                            <div>{{ \Illuminate\Support\Str::limit($warning, 300) }}</div>
                                        @endforeach
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
@endsection
