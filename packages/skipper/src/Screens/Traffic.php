<?php

declare(strict_types=1);

namespace Marque\Skipper\Screens;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use Marque\Bloodhound\Services\TrafficReport;

/**
 * The tracker's traffic: bloodhound's figures, shown in the admin panel
 * (Job #394).
 *
 * bloodhound carries no UI, so an API-only tracker installs none; the screen
 * lives here and is registered only when bloodhound is installed. It reads
 * everything through bloodhound's TrafficReport, the same figures
 * bloodhound:stats prints.
 */
class Traffic extends Component
{
    public int $hours = 24;

    public int $days = 14;

    public function mount(): void
    {
        $this->authorizeAdmin();
    }

    public function render(TrafficReport $report): View
    {
        // Again on every render: a Livewire update is a request of its own.
        $this->authorizeAdmin();

        $hours = $report->hours(max(1, min($this->hours, 24 * 14)));
        $days = $report->days(max(1, min($this->days, 400)));

        return view('skipper::livewire.screens.traffic', [
            'current' => $report->currentHour(),
            'hourRows' => $hours,
            'dayRows' => $days,
            'hourPeaks' => $report->peaks($hours),
            'dayPeaks' => $report->peaks($days),
            'maxHourAnnounces' => max(1, (int) $hours->max('announces')),
            'maxDayAnnounces' => max(1, (int) $days->max('announces')),
            'timezone' => (string) config('app.timezone', 'UTC'),
        ]);
    }

    /**
     * A UTC timestamp, in the app's timezone.
     */
    public function at(?int $timestamp, string $format): string
    {
        return $timestamp === null
            ? '-'
            : CarbonImmutable::createFromTimestampUTC($timestamp)->setTimezone((string) config('app.timezone', 'UTC'))->format($format);
    }

    /**
     * Seconds of a period that have happened, so the one in progress isn't
     * rated over time that hasn't come yet.
     */
    public function elapsed(int $start, int $length): int
    {
        return max(1, min($length, now()->getTimestamp() - $start));
    }

    private function authorizeAdmin(): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);
    }
}
