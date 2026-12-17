<?php

namespace App\Providers;

use App\Jobs\ProcessUploadedImageJob;
use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\ErpNotification;
use App\Models\KhataLog;
use App\Models\Order;
use App\Models\PaymentTransaction;
use App\Models\ProductCatalog;
use App\Models\ProductCategory;
use App\Models\RawMaterial;
use App\Models\ServicingTicket;
use App\Models\ShowroomExpense;
use App\Models\ShowroomStock;
use App\Models\User;
use App\Models\VisitorLead;
use App\Policies\ActivityLogPolicy;
use App\Policies\CustomerPolicy;
use App\Policies\ErpNotificationPolicy;
use App\Policies\KhataLogPolicy;
use App\Policies\OrderPolicy;
use App\Policies\ProductCatalogPolicy;
use App\Policies\ProductCategoryPolicy;
use App\Policies\RawMaterialPolicy;
use App\Policies\ShowroomExpensePolicy;
use App\Policies\ShowroomStockPolicy;
use App\Policies\UserPolicy;
use App\Policies\VisitorLeadPolicy;
use App\Services\AnalyticsService;
use App\Services\CatalogCacheService;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        if ($this->app->isProduction()) {
            URL::forceScheme('https');
        }

        Model::preventLazyLoading(! app()->isProduction());
        Model::preventSilentlyDiscardingAttributes(! app()->isProduction());

        DatePicker::configureUsing(fn (DatePicker $picker): DatePicker => $picker->closeOnDateSelection());

        FileUpload::configureUsing(fn (FileUpload $upload): FileUpload => $upload
            ->maxSize(15360)
            ->rules(['max:4096'])
            ->imageResizeMode('contain')
            ->imageResizeTargetWidth('1600')
            ->imageResizeTargetHeight('1600')
            ->imageResizeUpscale(false)
            ->extraInputAttributes(['accept' => 'image/*'])
            ->validationMessages([
                'max' => 'ছবিটি অনেক বড়, আবার চেষ্টা করুন',
                'uploaded' => 'ছবিটি অনেক বড়, আবার চেষ্টা করুন',
            ]));

        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(ProductCatalog::class, ProductCatalogPolicy::class);
        Gate::policy(ProductCategory::class, ProductCategoryPolicy::class);
        Gate::policy(Customer::class, CustomerPolicy::class);
        Gate::policy(Order::class, OrderPolicy::class);
        Gate::policy(RawMaterial::class, RawMaterialPolicy::class);
        Gate::policy(ShowroomStock::class, ShowroomStockPolicy::class);
        Gate::policy(KhataLog::class, KhataLogPolicy::class);
        Gate::policy(ShowroomExpense::class, ShowroomExpensePolicy::class);
        Gate::policy(VisitorLead::class, VisitorLeadPolicy::class);
        Gate::policy(ActivityLog::class, ActivityLogPolicy::class);
        Gate::policy(ErpNotification::class, ErpNotificationPolicy::class);

        foreach ([Order::class, PaymentTransaction::class, ShowroomExpense::class, KhataLog::class, ServicingTicket::class] as $modelClass) {
            $modelClass::saved(static fn () => AnalyticsService::flushCache());
            $modelClass::deleted(static fn () => AnalyticsService::flushCache());
        }

        foreach ([ProductCatalog::class, ProductCategory::class] as $catalogModel) {
            $catalogModel::saved(static fn () => CatalogCacheService::flush());
            $catalogModel::deleted(static fn () => CatalogCacheService::flush());
        }

        ProductCatalog::saved(static function (ProductCatalog $product): void {
            $path = trim((string) ($product->thumbnail_url ?? ''));
            if ($path !== '' && ! str_ends_with(strtolower($path), '.webp')) {
                ProcessUploadedImageJob::dispatch('public', $path, 'products_catalog', 'thumbnail_url', $product->id)
                    ->afterCommit();
            }
        });

        User::saved(static function (User $user): void {
            $path = trim((string) ($user->avatar_url ?? ''));
            if ($path !== '' && ! str_ends_with(strtolower($path), '.webp')) {
                ProcessUploadedImageJob::dispatch('public', $path, 'users', 'avatar_url', $user->id)
                    ->afterCommit();
            }
        });
    }
}
