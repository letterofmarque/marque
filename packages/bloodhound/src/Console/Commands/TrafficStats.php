<?php

declare(strict_types=1);

namespace Marque\Bloodhound\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Marque\Bloodhound\Models\TrackerTraffic;
use Marque\Bloodhound\Services\TrafficReport;

/**
 * The tracker's traffic, recent hours and days, with the peaks (Job #394).
 *
 * Times are shown in the app's timezone; the figures are stored by UTC hour
 * and day, so a day here is a UTC day, labelled with its local start.
 */
class TrafficStats extends Command
{
    protected $signature = 'bloodhound:stats
        {--hours=24 : How many recent hours}
        {--days=14 : How many recent days}
        {--json : Print the figures as JSON instead of tables}';

    protected $description = 'Show the tracker\'s traffic: recent hours and days, with peaks';

    public function handle(TrafficReport $report): int
    {
        $hours = $report->hours((int) $this->option('hours'));
        $days = $report->days((int) $this->option('days'));
        $current = $report->currentHour();

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'timezone' => $this->timezone(),
                'current_hour' => $current,
                'hours' => $hours->map(fn (TrackerTraffic $row) => $this->asArray($row))->values(),
                'days' => $days->map(fn (TrackerTraffic $row) => $this->asArray($row))->values(),
            ], JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        if ($hours->isEmpty() && $days->isEmpty() && $current === null) {
            $this->warn('No traffic recorded yet. Counting starts with the first announce; rows are written by bloodhound:fold-traffic, hourly on the scheduler (is `php artisan schedule:run` running every minute?).');

            return self::SUCCESS;
        }

        $this->line('Times in '.$this->timezone().'. Rates are per second over the period.');

        if ($current !== null) {
            $this->newLine();
            $this->line(sprintf(
                '<info>This hour so far</info> (from %s): %s announces, %s scrapes, %s refused, %s members, busiest minute %s announces',
                $this->time($current['period_start'], 'H:i'),
                number_format($current['announces']),
                number_format($current['scrapes']),
                number_format(array_sum($current['refusals'])),
                number_format($current['distinct_members']),
                number_format($current['busiest_minute_announces']),
            ));
        }

        $this->section("Last {$this->option('hours')} hours", $hours, 3_600, 'D H:i', $report);
        $this->section("Last {$this->option('days')} days (UTC days, shown from their local start)", $days, 86_400, 'D j M H:i', $report);

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, TrackerTraffic>  $rows
     */
    private function section(string $title, Collection $rows, int $seconds, string $format, TrafficReport $report): void
    {
        if ($rows->isEmpty()) {
            return;
        }

        $this->newLine();
        $this->line("<info>{$title}</info>");

        $this->table(
            ['from', 'announces', '/s', 'busiest min /s', 'scrapes', 'completions', 'refused', 'addresses', 'members', 'peers', 'seeders', 'torrents'],
            $rows->map(fn (TrackerTraffic $row) => [
                $this->time($row->period_start, $format),
                number_format($row->announces),
                TrafficReport::perSecond($row->announces, $this->elapsed($row->period_start, $seconds)),
                TrafficReport::perSecond($row->busiest_minute_announces, 60),
                number_format($row->scrapes),
                number_format($row->completions),
                number_format($row->refused),
                $this->maybe($row->distinct_ips),
                $this->maybe($row->distinct_members),
                $this->maybe($row->peers),
                $this->maybe($row->seeders),
                $this->maybe($row->active_torrents),
            ])->all(),
        );

        $peaks = $report->peaks($rows);

        if ($peaks['busiest_minute_at'] !== null) {
            $this->line(sprintf(
                'Busiest minute: %s, %s announces (%s/s).',
                $this->time($peaks['busiest_minute_at'], 'D j M H:i'),
                number_format($peaks['busiest_minute_announces']),
                TrafficReport::perSecond($peaks['busiest_minute_announces'], 60),
            ));
        }

        if ($peaks['busiest_hour'] !== null) {
            $this->line(sprintf(
                'Busiest hour: %s, %s announces (%s/s).',
                $this->time($peaks['busiest_hour']->period_start, 'D j M H:i'),
                number_format($peaks['busiest_hour']->announces),
                TrafficReport::perSecond($peaks['busiest_hour']->announces, 3_600),
            ));
        }

        if ($peaks['peak_peers'] !== null) {
            $this->line('Most peers: '.number_format($peaks['peak_peers']).'.');
        }

        if ($peaks['refusals'] !== []) {
            $this->line('Refused: '.collect($peaks['refusals'])->map(fn ($n, $code) => "{$code} ".number_format($n))->implode(', ').'.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function asArray(TrackerTraffic $row): array
    {
        return ['start' => $this->time($row->period_start, DATE_ATOM)] + $row->only([
            'period_start', 'announces', 'scrapes', 'completions', 'refused', 'refusals',
            'distinct_ips', 'distinct_members', 'busiest_minute_at', 'busiest_minute_announces',
            'busiest_minute_scrapes', 'peers', 'seeders', 'leechers', 'active_torrents',
        ]);
    }

    /**
     * Seconds of the period that have happened: all of a past one, and only
     * the part so far of the one in progress, so today's rate isn't averaged
     * over hours that haven't come yet.
     */
    private function elapsed(int $start, int $length): int
    {
        return max(1, min($length, now()->getTimestamp() - $start));
    }

    private function time(int $timestamp, string $format): string
    {
        return CarbonImmutable::createFromTimestampUTC($timestamp)->setTimezone($this->timezone())->format($format);
    }

    private function timezone(): string
    {
        return (string) config('app.timezone', 'UTC');
    }

    private function maybe(?int $value): string
    {
        return $value === null ? '-' : number_format($value);
    }
}
