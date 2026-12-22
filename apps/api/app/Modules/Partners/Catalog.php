<?php

namespace App\Modules\Partners;

use App\Modules\Partners\Models\PartnerPackage;

/** Bentuk publik paket. Label manfaat ada di sini, angkanya di partner_packages. */
class Catalog
{
    private const LABELS = [
        'active_listings' => 'Listing aktif', 'photos_per_listing' => 'Foto per listing', 'pins_per_month' => 'Pin thread per bulan',
        'category_banners_per_month' => 'Banner kategori per bulan', 'home_banner_rotation' => 'Banner home bergiliran',
        'booth_discount_percent' => 'Diskon booth event (%)', 'free_main_booth' => 'Booth utama gratis', 'search_priority' => 'Prioritas pencarian',
        'stats_level' => 'Statistik', 'highlights' => 'Highlight profil', 'fast_response' => 'Label Fast Response', 'guarantee' => 'Garansi awal',
        'showcases' => 'Etalase sendiri', 'vouchers' => 'Voucher member', 'leads' => 'Leads penawaran dan booking',
        'exclusive_region' => 'Eksklusif per wilayah', 'free_coverage_per_year' => 'Liputan admin per tahun',
    ];

    /** Kunci yang nilai null-nya berarti tanpa batas, bukan tidak ada. */
    private const UNLIMITED = ['active_listings'];

    public function shape(PartnerPackage $package): array
    {
        return [
            'code' => $package->code, 'name' => $package->name, 'rank' => $package->rank,
            'price_yearly' => $package->price, 'price_monthly_equivalent' => intdiv($package->price, $package->duration_months),
            'duration_months' => $package->duration_months, 'highlight_label' => $package->highlight_label,
            'benefits' => collect(self::LABELS)->map(function (string $label, string $key) use ($package) {
                $value = $package->benefits[$key] ?? null;
                $unlimited = $value === null && in_array($key, self::UNLIMITED, true);

                return ['key' => $key, 'label' => $label, 'value' => $unlimited ? 'tanpa batas' : $value,
                    'included' => $unlimited || ! in_array($value, [null, false, 0], true)];
            })->values()->all(),
        ];
    }
}
