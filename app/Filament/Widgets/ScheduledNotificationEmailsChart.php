<?php

namespace App\Filament\Widgets;

use App\Models\Email;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Scheduled-notification e-mails per day, sent vs failed, for the current user.
 */
class ScheduledNotificationEmailsChart extends ChartWidget
{
    protected static ?int $sort = 4;

    protected ?string $heading = 'Scheduled notification e-mails per day';

    protected ?string $pollingInterval = '30s';

    protected int|string|array $columnSpan = 'full';

    protected ?string $maxHeight = '280px';

    public ?string $filter = '30';

    // Validated as a pair (colorblind-safe in light and dark): blue = sent, red = failed.
    private const SENT_COLOR = '#2a78d6';

    private const FAILED_COLOR = '#dc3c3d';

    protected function getFilters(): ?array
    {
        return ['7' => 'Last 7 days', '30' => 'Last 30 days', '90' => 'Last 90 days'];
    }

    protected function getData(): array
    {
        $days = in_array($this->filter, ['7', '30', '90'], true) ? (int) $this->filter : 30;
        $start = Carbon::today()->subDays($days - 1);

        // Sent e-mails count on the day they were sent, failed ones on the day they last failed.
        $counts = Email::query()
            ->where('user_id', Auth::id())
            ->whereNotNull('scheduled_notification_run_id')
            ->whereIn('status', ['sent', 'failed'])
            ->where(DB::raw('COALESCE(sent_at, updated_at)'), '>=', $start)
            ->groupBy('day', 'status')
            ->get([DB::raw('DATE(COALESCE(sent_at, updated_at)) as day'), 'status', DB::raw('COUNT(*) as total')]);

        $labels = $sent = $failed = [];
        for ($date = $start->copy(); $date->lte(Carbon::today()); $date->addDay()) {
            $day = $date->toDateString();
            $labels[] = $date->format('M j');
            $sent[] = (int) ($counts->first(fn ($c) => $c->day === $day && $c->status === 'sent')?->total ?? 0);
            $failed[] = (int) ($counts->first(fn ($c) => $c->day === $day && $c->status === 'failed')?->total ?? 0);
        }

        return [
            'datasets' => [
                [
                    'label' => 'Sent',
                    'data' => $sent,
                    'backgroundColor' => self::SENT_COLOR,
                    'borderColor' => self::SENT_COLOR,
                    'borderRadius' => 0, // the segment below Failed stays square
                    'borderSkipped' => 'start',
                    'maxBarThickness' => 24,
                ],
                [
                    'label' => 'Failed',
                    'data' => $failed,
                    'backgroundColor' => self::FAILED_COLOR,
                    'borderColor' => self::FAILED_COLOR,
                    'borderRadius' => 4,
                    'borderSkipped' => 'start',
                    'maxBarThickness' => 24,
                ],
            ],
            'labels' => $labels,
        ];
    }

    protected function getOptions(): array
    {
        return [
            'scales' => [
                'x' => ['stacked' => true, 'grid' => ['display' => false]],
                'y' => ['stacked' => true, 'beginAtZero' => true, 'ticks' => ['precision' => 0]],
            ],
            'plugins' => [
                'legend' => ['display' => true, 'position' => 'top', 'align' => 'end'],
                'tooltip' => ['mode' => 'index', 'intersect' => false],
            ],
            'interaction' => ['mode' => 'index', 'intersect' => false],
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }
}
