<?php

namespace App\Support;

use Modules\Cargo\Entities\Package;

class WmsParcelCategory
{
    public function electronicsPackageIds(): array
    {
        return Package::where('name->en', 'Electronics Goods')->pluck('id')->all();
    }

    public function locationPrefix(?string $origin, bool $hasElectronics): string
    {
        if (preg_match('/\b(?:dubai|united arab emirates|uae)\b/i', $origin ?? '')) {
            return 'D';
        }

        return $hasElectronics ? 'E' : 'G';
    }
}
