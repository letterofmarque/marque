@php
    use Marque\Bloodhound\Services\TrafficReport;
@endphp

<div class="flex h-full w-full flex-1 flex-col gap-6" wire:poll.60s>
    <div class="flex flex-wrap items-baseline justify-between gap-2">
        <x-deck::heading size="xl">{{ __('Traffic') }}</x-deck::heading>
        <x-deck::text class="text-sm text-zinc-500">{{ __('Times in :tz. Rates are per second over the period.', ['tz' => $timezone]) }}</x-deck::text>
    </div>

    @if ($current === null && $hourRows->isEmpty() && $dayRows->isEmpty())
        <div class="rounded-xl border border-zinc-200 p-6 dark:border-zinc-700" data-traffic-empty>
            <x-deck::text>{{ __('No traffic recorded yet.') }}</x-deck::text>
            <x-deck::text class="mt-2 text-sm text-zinc-500">
                {{ __('Counting starts with the first announce. Rows are written by bloodhound:fold-traffic, hourly on the scheduler: check that php artisan schedule:run runs every minute.') }}
            </x-deck::text>
        </div>
    @else
        {{-- The worst moments in the last :hours hours: how bad it got, not only the average. --}}
        <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
            <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700" data-traffic-card="this-hour">
                <div class="text-xs uppercase tracking-wide text-zinc-500">{{ __('This hour so far') }}</div>
                <div class="mt-1 text-2xl font-semibold tabular-nums">{{ number_format($current['announces'] ?? 0) }}</div>
                <div class="text-sm text-zinc-500">
                    {{ __('announces, :members members', ['members' => number_format($current['distinct_members'] ?? 0)]) }}
                </div>
            </div>

            <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700" data-traffic-card="busiest-minute">
                <div class="text-xs uppercase tracking-wide text-zinc-500">{{ __('Busiest minute, :n hours', ['n' => $hours]) }}</div>
                <div class="mt-1 text-2xl font-semibold tabular-nums">{{ TrafficReport::perSecond($hourPeaks['busiest_minute_announces'], 60) }}/s</div>
                <div class="text-sm text-zinc-500">
                    {{ number_format($hourPeaks['busiest_minute_announces']) }} {{ __('announces at') }} {{ $this->at($hourPeaks['busiest_minute_at'], 'D H:i') }}
                </div>
            </div>

            <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700" data-traffic-card="busiest-hour">
                <div class="text-xs uppercase tracking-wide text-zinc-500">{{ __('Busiest hour') }}</div>
                @if ($hourPeaks['busiest_hour'])
                    <div class="mt-1 text-2xl font-semibold tabular-nums">{{ TrafficReport::perSecond($hourPeaks['busiest_hour']->announces, 3600) }}/s</div>
                    <div class="text-sm text-zinc-500">
                        {{ number_format($hourPeaks['busiest_hour']->announces) }} {{ __('announces from') }} {{ $this->at($hourPeaks['busiest_hour']->period_start, 'D H:i') }}
                    </div>
                @else
                    <div class="mt-1 text-2xl font-semibold">-</div>
                @endif
            </div>

            <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700" data-traffic-card="peers">
                <div class="text-xs uppercase tracking-wide text-zinc-500">{{ __('Most peers') }}</div>
                <div class="mt-1 text-2xl font-semibold tabular-nums">{{ $hourPeaks['peak_peers'] === null ? '-' : number_format($hourPeaks['peak_peers']) }}</div>
                <div class="text-sm text-zinc-500">
                    @if ($hourPeaks['refusals'] !== [])
                        {{ __('Refused:') }}
                        {{ collect($hourPeaks['refusals'])->take(3)->map(fn ($n, $code) => $code.' '.number_format($n))->implode(', ') }}
                    @else
                        {{ __('Nothing refused') }}
                    @endif
                </div>
            </div>
        </div>

        @foreach ([
            ['title' => __('Last :n hours', ['n' => $hours]), 'rows' => $hourRows, 'seconds' => 3600, 'format' => 'D H:i', 'max' => $maxHourAnnounces, 'key' => 'hours'],
            ['title' => __('Last :n days (UTC days, shown from their local start)', ['n' => $days]), 'rows' => $dayRows, 'seconds' => 86400, 'format' => 'D j M H:i', 'max' => $maxDayAnnounces, 'key' => 'days'],
        ] as $section)
            @if ($section['rows']->isNotEmpty())
                <div class="flex flex-col gap-2" data-traffic-section="{{ $section['key'] }}">
                    <x-deck::heading size="lg">{{ $section['title'] }}</x-deck::heading>

                    <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
                        <x-deck::table>
                            <thead>
                                <tr class="border-b border-zinc-200 dark:border-zinc-700">
                                    @foreach ([__('From'), __('Announces'), '', __('/s'), __('Busiest min /s'), __('Scrapes'), __('Completions'), __('Refused'), __('Addresses'), __('Members'), __('Peers'), __('Torrents')] as $label)
                                        <th class="px-3 py-2 text-left font-medium whitespace-nowrap text-zinc-500 dark:text-zinc-400">{{ $label }}</th>
                                    @endforeach
                                </tr>
                            </thead>

                            <tbody class="divide-y divide-zinc-200 tabular-nums dark:divide-zinc-700">
                                @foreach ($section['rows']->reverse() as $row)
                                    <tr wire:key="{{ $section['key'] }}-{{ $row->period_start }}">
                                        <td class="px-3 py-2 whitespace-nowrap">{{ $this->at($row->period_start, $section['format']) }}</td>
                                        <td class="px-3 py-2 text-right">{{ number_format($row->announces) }}</td>
                                        <td class="w-40 px-3 py-2">
                                            <div class="h-2 rounded bg-zinc-100 dark:bg-zinc-800">
                                                <div class="h-2 rounded bg-zinc-500" style="width: {{ round($row->announces / $section['max'] * 100) }}%"></div>
                                            </div>
                                        </td>
                                        <td class="px-3 py-2 text-right">{{ TrafficReport::perSecond($row->announces, $this->elapsed($row->period_start, $section['seconds'])) }}</td>
                                        <td class="px-3 py-2 text-right">{{ TrafficReport::perSecond($row->busiest_minute_announces, 60) }}</td>
                                        <td class="px-3 py-2 text-right">{{ number_format($row->scrapes) }}</td>
                                        <td class="px-3 py-2 text-right">{{ number_format($row->completions) }}</td>
                                        <td class="px-3 py-2 text-right" @if ($row->refusals !== []) title="{{ collect($row->refusals)->map(fn ($n, $code) => $code.': '.$n)->implode(', ') }}" @endif>{{ number_format($row->refused) }}</td>
                                        <td class="px-3 py-2 text-right">{{ $row->distinct_ips === null ? '-' : number_format($row->distinct_ips) }}</td>
                                        <td class="px-3 py-2 text-right">{{ $row->distinct_members === null ? '-' : number_format($row->distinct_members) }}</td>
                                        <td class="px-3 py-2 text-right">{{ $row->peers === null ? '-' : number_format($row->peers) }}</td>
                                        <td class="px-3 py-2 text-right">{{ $row->active_torrents === null ? '-' : number_format($row->active_torrents) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </x-deck::table>
                    </div>
                </div>
            @endif
        @endforeach
    @endif
</div>
