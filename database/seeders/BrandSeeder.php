<?php

namespace Database\Seeders;

use App\Models\Brand;
use App\Models\User;
use App\Models\Website;
use Illuminate\Database\Seeder;

class BrandSeeder extends Seeder
{
    /**
     * The first brand, Moggies International, owned by the laptop's owner. Safe to run again.
     */
    public function run(): void
    {
        $brand = Brand::firstOrCreate(
            ['slug' => 'moggies-international'],
            ['name' => 'Moggies International'],
        );
        $brand->users()->syncWithoutDetaching([User::localOwner()->id]);

        // Its two websites, without keys (SM-012); the owner pastes each site's key on the Websites page.
        foreach (Website::MOGGIES as $site) {
            $brand->websites()->firstOrCreate(['short_name' => $site['short_name']], $site);
        }
    }
}
