<?php

namespace Database\Seeders;

// Lucky draw demo on 26 Nov 2026 for the "Musandam Winter Nights" event: same visitors and prizes
// as LuckyDrawDemoSeeder, on a fixed day.
//
// Run with: php artisan db:seed --class=NovemberLuckyDrawSeeder
class NovemberLuckyDrawSeeder extends LuckyDrawDemoSeeder
{
    protected ?string $date = '2026-11-26';

    protected string $slug = 'musandam-winter-nights-2026';

    protected array $title = ['en' => 'Musandam Winter Nights 2026', 'ar' => 'ليالي مسندم الشتوية 2026'];
}
