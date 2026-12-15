<?php

namespace App\Http\Controllers;

use App\Models\Package;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Package catalog management.
 *
 * Editing a package (name, price, lessons) never changes students who already bought it:
 * each student keeps a copy of the name, price and lessons from the moment of purchase.
 */
class PackageController extends Controller
{
    public function store(Request $request)
    {
        $validated = $this->validatePackage($request);

        $package = Package::create($validated);

        return $this->ok($package);
    }

    public function update(Request $request, $id)
    {
        $package = Package::findOrFail($id);
        $validated = $this->validatePackage($request, $package);

        $package->update($validated);

        return $this->ok($package);
    }

    /**
     * Activate / deactivate: inactive packages can't be bought, but students who have it keep it.
     */
    public function setActive(Request $request, $id)
    {
        $validated = $request->validate(['is_active' => 'required|boolean']);
        $package = Package::findOrFail($id);

        if ($validated['is_active'] && (float) $package->price <= 0) {
            return response()->json([
                'success' => false,
                'message' => __('Asigna un precio al paquete antes de activarlo.'),
            ], 422);
        }

        $package->update(['is_active' => $validated['is_active']]);

        return $this->ok($package);
    }

    /**
     * Only packages nobody has bought can be deleted; otherwise deactivate them.
     */
    public function destroy($id)
    {
        $package = Package::withCount('students')->findOrFail($id);

        if ($package->students_count > 0) {
            return response()->json([
                'success' => false,
                'message' => __('No se puede eliminar: :count estudiante(s) compraron este paquete. Desactívalo para que no se pueda vender.', ['count' => $package->students_count]),
            ], 422);
        }

        $package->delete();

        return response()->json(['success' => true]);
    }

    private function validatePackage(Request $request, ?Package $package = null): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('packages', 'name')->ignore($package?->id)],
            'description' => 'nullable|string|max:255',
            'lessons' => 'required|integer|min:0|max:200',
            'includes_prelicensing' => 'nullable|boolean',
            'includes_road_test_appointment' => 'nullable|boolean',
            'includes_road_test_car' => 'nullable|boolean',
            'price' => 'required|numeric|min:0|max:99999.99',
            'is_active' => 'required|boolean',
            'show_on_landing' => 'required|boolean',
            'sort_order' => 'nullable|integer|min:0|max:9999',
            'is_featured' => 'required|boolean',
            'badge_text' => 'nullable|string|max:40',
            'is_individual_service' => 'required|boolean',
            'service_group' => 'nullable|string|max:60',
            'is_on_sale' => 'required|boolean',
            'sale_price' => 'nullable|required_if:is_on_sale,true|numeric|min:0|max:99999.99',
            'sale_starts_on' => 'nullable|date',
            'sale_ends_on' => 'nullable|date|after_or_equal:sale_starts_on',
        ], [
            'name.unique' => __('Ya existe un paquete con ese nombre.'),
            'sale_price.required_if' => __('Indica el precio especial de la oferta.'),
            'sale_ends_on.after_or_equal' => __('La oferta no puede terminar antes de empezar.'),
        ]);

        if ($validated['is_active'] && (float) $validated['price'] <= 0) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'price' => __('Un paquete activo debe tener un precio mayor a $0.'),
            ]);
        }
        if ($validated['is_on_sale'] && (float) $validated['sale_price'] >= (float) $validated['price']) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'sale_price' => __('El precio especial debe ser menor al precio regular.'),
            ]);
        }

        $validated['name'] = trim($validated['name']);
        foreach (['includes_prelicensing', 'includes_road_test_appointment', 'includes_road_test_car'] as $flag) {
            $validated[$flag] = (bool) ($validated[$flag] ?? false);
        }
        $validated['sort_order'] = (int) ($validated['sort_order'] ?? 0);
        $validated['badge_text'] = trim((string) ($validated['badge_text'] ?? '')) ?: null;
        $validated['service_group'] = $validated['is_individual_service']
            ? (trim((string) ($validated['service_group'] ?? '')) ?: null)
            : null;

        return $validated;
    }

    private function ok(Package $package)
    {
        return response()->json([
            'success' => true,
            'package' => $package->loadCount('students')->toDashboardArray(),
        ]);
    }

    /**
     * Active packages marked "show on landing" for the public website (newyorkdrivingschool.academy):
     * "data" = Discount Packages carousel, "services" = Individual Services (grouped by service_group).
     * Ordered by sort_order, then price; service groups follow the order of their first service.
     */
    public function publicIndex()
    {
        $packages = Package::where('is_active', true)
            ->where('show_on_landing', true)
            ->orderBy('sort_order')
            ->orderBy('price')
            ->orderBy('name')
            ->get();

        [$services, $regular] = $packages->partition(fn ($p) => $p->is_individual_service);

        return response()->json([
            'data' => $regular->values()->map->toPublicArray(),
            'services' => $services->values()->map->toPublicArray(),
            'lesson_minutes' => \App\Models\Lesson::SLOT_MINUTES,
        ])->header('Cache-Control', 'public, max-age=300');
    }
}
