<?php

namespace App\Support;

use Filament\Support\Assets\AssetManager;
use Filament\Support\Assets\Js;

class ErpAssetManager extends AssetManager
{
    /**
     * Exclude Filament's unused 90 KB echo.js bundle (we use polling on cPanel shared hosting).
     */
    public function getScripts(?array $packages = null, bool $withCore = true): array
    {
        return array_values(array_filter(
            parent::getScripts($packages, $withCore),
            static fn (Js $asset): bool => ! ($asset->getId() === 'echo' && $asset->getPackage() === 'filament/filament'),
        ));
    }
}
