<?php

namespace App\Filament\Widgets;

use App\Enums\UserRole;
use App\Filament\Pages\AllInQuery;
use App\Filament\Pages\Reports;
use App\Filament\Resources\OrderResource;
use App\Filament\Resources\RawMaterialResource;
use App\Filament\Resources\UserResource;
use App\Support\ErpDate;
use Filament\Widgets\Widget;

class ErpWelcomeBanner extends Widget
{
    protected static string $view = 'filament.widgets.erp-welcome-banner';

    protected static ?int $sort = 0;

    protected int|string|array $columnSpan = 'full';

    protected static bool $isLazy = false;

    public function getViewData(): array
    {
        $user = auth()->user();
        $role = $user?->role;
        $todayDhaka = ErpDate::nowDhaka()->format('l, d M Y');

        if ($role === UserRole::FactoryManager) {
            $primaryUrl = OrderResource::getUrl('index');
            $primaryLabel = 'Factory Jobs';
            $secondaryUrl = RawMaterialResource::getUrl('index');
            $secondaryLabel = 'Raw Materials';
            $phoneActionUrl = OrderResource::getUrl('index');
            $phoneActionLabel = 'View Orders';
        } elseif ($role === UserRole::SuperAdmin) {
            $primaryUrl = Reports::getUrl();
            $primaryLabel = 'Reports & Export';
            $secondaryUrl = UserResource::getUrl('index');
            $secondaryLabel = 'Manage Staff';
            $phoneActionUrl = OrderResource::getUrl('index');
            $phoneActionLabel = 'View Orders';
        } elseif ($role === UserRole::Admin) {
            $primaryUrl = Reports::getUrl();
            $primaryLabel = 'Reports & Export';
            $secondaryUrl = AllInQuery::getUrl();
            $secondaryLabel = 'All in Query';
            $phoneActionUrl = OrderResource::getUrl('index');
            $phoneActionLabel = 'View Orders';
        } else {
            $primaryUrl = OrderResource::getUrl('create');
            $primaryLabel = '+ New Order';
            $secondaryUrl = OrderResource::getUrl('index');
            $secondaryLabel = 'View Orders';
            $phoneActionUrl = OrderResource::getUrl('index');
            $phoneActionLabel = 'View Orders';
        }

        $displayName = trim((string) ($user?->name ?? 'User'));
        $words = preg_split('/\s+/', $displayName) ?: [];
        $initials = count($words) >= 2
            ? strtoupper(mb_substr($words[0], 0, 1).mb_substr($words[1], 0, 1))
            : strtoupper(mb_substr($displayName, 0, 2));

        return [
            'user' => $user,
            'displayName' => $displayName,
            'initials' => $initials,
            'roleLabel' => $role?->label() ?? 'Staff',
            'todayDhaka' => $todayDhaka,
            'primaryUrl' => $primaryUrl,
            'primaryLabel' => $primaryLabel,
            'secondaryUrl' => $secondaryUrl,
            'secondaryLabel' => $secondaryLabel,
            'phoneActionUrl' => $phoneActionUrl,
            'phoneActionLabel' => $phoneActionLabel,
        ];
    }
}
