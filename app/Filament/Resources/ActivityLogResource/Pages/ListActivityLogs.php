<?php

namespace App\Filament\Resources\ActivityLogResource\Pages;

use App\Filament\Resources\ActivityLogResource;
use App\Models\ActivityLog;
use App\Models\User;
use App\Support\ActivityLogPresenter;
use App\Support\ErpDate;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;

class ListActivityLogs extends ListRecords
{
    protected static string $resource = ActivityLogResource::class;

    protected static string $view = 'filament.resources.activity-log-resource.pages.list-activity-logs';

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: 'all')]
    public string $categoryFilter = 'all';

    #[Url(except: '')]
    public string $personFilter = '';

    #[Url(except: '')]
    public string $dateFilter = '';

    public int $perPageCount = 40;

    public ?int $selectedLogId = null;

    public function getTitle(): string|Htmlable
    {
        return 'Activity Logs';
    }

    public function getHeading(): string|Htmlable
    {
        return '';
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    public function setCategoryFilter(string $cat): void
    {
        $allowed = array_merge(['all'], array_keys(ActivityLogPresenter::CATEGORIES));
        $this->categoryFilter = in_array($cat, $allowed, true) ? $cat : 'all';
        $this->perPageCount = 40;
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->categoryFilter = 'all';
        $this->personFilter = '';
        $this->dateFilter = '';
        $this->perPageCount = 40;
    }

    public function loadMore(): void
    {
        $this->perPageCount += 40;
    }

    public function openDetail(int $logId): void
    {
        $this->selectedLogId = $logId;
    }

    public function closeDetail(): void
    {
        $this->selectedLogId = null;
    }

    /**
     * @return Collection<int, User>
     */
    public function getStaffOptionsProperty(): Collection
    {
        return User::query()->orderBy('name')->get(['id', 'name']);
    }

    /**
     * @return array{
     *     groups: array<string, array{label: string, items: array<int, array<string, mixed>>}>,
     *     total_shown: int,
     *     has_more: bool
     * }
     */
    public function getPresentedLogsProperty(): array
    {
        $query = ActivityLog::query()
            ->with('user:id,name')
            ->orderByDesc('id');

        if ($this->personFilter !== '' && ctype_digit($this->personFilter)) {
            $query->where('user_id', (int) $this->personFilter);
        }

        if ($this->dateFilter !== '') {
            try {
                [$startUtc, $endUtc] = ErpDate::dhakaDateRangeToUtc($this->dateFilter, $this->dateFilter);
                $query->whereBetween('created_at', [$startUtc, $endUtc]);
            } catch (\Throwable) {
            }
        }

        $search = trim($this->search);
        if ($search !== '') {
            $query->where(function ($q) use ($search): void {
                $q->where('action_summary', 'like', '%'.$search.'%')
                    ->orWhere('action_code', 'like', '%'.$search.'%')
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', '%'.$search.'%'));
            });
        }

        // Fetch enough rows to satisfy category filtering without scanning the whole table
        $limit = $this->categoryFilter === 'all' ? ($this->perPageCount + 1) : ($this->perPageCount * 4 + 1);
        $raw = $query->limit($limit)->get();

        $presented = [];
        foreach ($raw as $log) {
            if ($this->categoryFilter !== 'all' && ActivityLogPresenter::categoryFor($log) !== $this->categoryFilter) {
                continue;
            }
            $presented[] = ActivityLogPresenter::present($log);
            if (count($presented) > $this->perPageCount) {
                break;
            }
        }

        $hasMore = count($presented) > $this->perPageCount;
        if ($hasMore) {
            array_pop($presented);
        }

        $groups = [];
        foreach ($presented as $item) {
            $gKey = $item['group_key'];
            if (! isset($groups[$gKey])) {
                $groups[$gKey] = [
                    'label' => $item['group_label'],
                    'items' => [],
                ];
            }
            $groups[$gKey]['items'][] = $item;
        }

        return [
            'groups' => $groups,
            'total_shown' => count($presented),
            'has_more' => $hasMore,
        ];
    }

    /**
     * @return ?array<string, mixed>
     */
    public function getSelectedLogDetailProperty(): ?array
    {
        if (! $this->selectedLogId) {
            return null;
        }

        $log = ActivityLog::query()->with('user:id,name')->find($this->selectedLogId);

        return $log ? ActivityLogPresenter::present($log) : null;
    }
}
