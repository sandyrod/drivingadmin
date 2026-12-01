<?php

namespace App\Http\Controllers;

use App\Models\Package;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;

/**
 * Public price lists (no login) to send to customers: active packages and active individual services.
 * Generated from the package catalog; they show today's prices (special price while it applies).
 * English by default (customers); ?lang=es shows it in Spanish.
 */
class PriceListController extends Controller
{
    public function packages(Request $request)
    {
        $this->useLocale($request);

        $items = $this->activePackages(false)->get();

        return view('price-list', [
            'kind' => 'packages',
            'title' => __('Paquetes'),
            'groups' => collect([['name' => null, 'items' => $items]]),
            'lessonMinutes' => \App\Models\Lesson::SLOT_MINUTES,
        ]);
    }

    public function services(Request $request)
    {
        $this->useLocale($request);

        // One block per group, in the order of the group's first service
        $groups = $this->activePackages(true)->get()
            ->groupBy(fn ($p) => $p->service_group ?: __('Servicios'))
            ->map(fn ($items, $name) => ['name' => $name, 'items' => $items])
            ->values();

        return view('price-list', [
            'kind' => 'services',
            'title' => __('Servicios Individuales'),
            'groups' => $groups,
            'lessonMinutes' => \App\Models\Lesson::SLOT_MINUTES,
        ]);
    }

    private function activePackages(bool $services)
    {
        return Package::where('is_active', true)
            ->where('is_individual_service', $services)
            ->orderBy('sort_order')
            ->orderBy('price')
            ->orderBy('name');
    }

    private function useLocale(Request $request): void
    {
        $locale = $request->query('lang') === 'es' ? 'es' : 'en';
        App::setLocale($locale);
        Carbon::setLocale($locale);
    }
}
