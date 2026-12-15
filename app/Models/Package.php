<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Package extends Model
{
    protected $fillable = [
        'name',
        'description',
        'lessons',
        'includes_prelicensing',
        'includes_road_test_appointment',
        'includes_road_test_car',
        'price',
        'is_active',
        'show_on_landing',
        'sort_order',
        'is_featured',
        'badge_text',
        'is_individual_service',
        'service_group',
        'is_on_sale',
        'sale_price',
        'sale_starts_on',
        'sale_ends_on',
    ];

    protected function casts(): array
    {
        return [
            'lessons' => 'integer',
            'includes_prelicensing' => 'boolean',
            'includes_road_test_appointment' => 'boolean',
            'includes_road_test_car' => 'boolean',
            'price' => 'decimal:2',
            'is_active' => 'boolean',
            'show_on_landing' => 'boolean',
            'sort_order' => 'integer',
            'is_featured' => 'boolean',
            'is_individual_service' => 'boolean',
            'is_on_sale' => 'boolean',
            'sale_price' => 'decimal:2',
            'sale_starts_on' => 'date',
            'sale_ends_on' => 'date',
        ];
    }

    public function students()
    {
        return $this->hasMany(Student::class);
    }

    /**
     * The special price applies today: marked on sale, with a price, and inside its period
     * (an empty start or end date means no limit on that side).
     */
    public function saleIsActive(): bool
    {
        if (!$this->is_on_sale || $this->sale_price === null) {
            return false;
        }
        $today = today();

        return (!$this->sale_starts_on || $this->sale_starts_on->lte($today))
            && (!$this->sale_ends_on || $this->sale_ends_on->gte($today));
    }

    /**
     * Price charged today: the special price while it applies, otherwise the regular price.
     */
    public function currentPrice(): float
    {
        return $this->saleIsActive() ? (float) $this->sale_price : (float) $this->price;
    }

    /**
     * Shape used by the admin dashboard JS.
     * students_count is available when loaded with withCount('students').
     */
    public function toDashboardArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'lessons' => (int) $this->lessons,
            'includes_prelicensing' => (bool) $this->includes_prelicensing,
            'includes_road_test_appointment' => (bool) $this->includes_road_test_appointment,
            'includes_road_test_car' => (bool) $this->includes_road_test_car,
            'price' => (float) $this->price,
            'current_price' => $this->currentPrice(),
            'is_active' => (bool) $this->is_active,
            'show_on_landing' => (bool) $this->show_on_landing,
            'sort_order' => (int) $this->sort_order,
            'is_featured' => (bool) $this->is_featured,
            'badge_text' => $this->badge_text,
            'is_individual_service' => (bool) $this->is_individual_service,
            'service_group' => $this->service_group,
            'is_on_sale' => (bool) $this->is_on_sale,
            'sale_price' => $this->sale_price !== null ? (float) $this->sale_price : null,
            'sale_starts_on' => $this->sale_starts_on?->toDateString(),
            'sale_ends_on' => $this->sale_ends_on?->toDateString(),
            'sale_active' => $this->saleIsActive(),
            'students_count' => (int) ($this->students_count ?? $this->students()->count()),
        ];
    }

    /**
     * Shape used by the public website.
     */
    public function toPublicArray(): array
    {
        $sale = $this->saleIsActive();

        return [
            'name' => $this->name,
            'description' => $this->description,
            'lessons' => (int) $this->lessons,
            'price' => (float) $this->price,
            'sale_price' => $sale ? (float) $this->sale_price : null,
            'sale_ends_on' => $sale ? $this->sale_ends_on?->toDateString() : null,
            'featured' => (bool) $this->is_featured,
            'badge' => $this->badge_text,
            'group' => $this->service_group,
        ];
    }
}
