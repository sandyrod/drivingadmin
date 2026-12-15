<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Student extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'contract_number',
        'first_name',
        'middle_name',
        'last_name',
        'birth_date',
        'gender',
        'address',
        'city',
        'state',
        'zip_code',
        'phone',
        'email',
        'height',
        'eye_color',
        'is_organ_donor',
        'student_photo_url',
        'package_id',
        'package_lessons',
        'package',
        'transmission',
        'plan_cost',
        'paid_amount',
        'debt_amount',
        'status',
        // Extra profile data
        'suffix',
        'apt',
        'other_phone',
        'other_phone_desc',
        'secondary_email',
        'parent_name',
        'parent_phone',
        'high_school',
        'restrictions',
        'endorsements',
        'certificate_number',
        'certificate_expiry',
        'pickup_location',
        'preferred_instructor_id',
        'is_problematic',
        'language',
    ];

    /**
     * Profile fields edited from the student form, with their validation rules
     * (shared by create and update).
     */
    public const PROFILE_RULES = [
        'suffix' => 'nullable|string|max:10',
        'apt' => 'nullable|string|max:20',
        'other_phone' => 'nullable|string|max:30',
        'other_phone_desc' => 'nullable|string|max:50',
        'secondary_email' => 'nullable|email|max:255',
        'parent_name' => 'nullable|string|max:150',
        'parent_phone' => 'nullable|string|max:30',
        'high_school' => 'nullable|string|max:150',
        'restrictions' => 'nullable|string|max:100',
        'endorsements' => 'nullable|string|max:100',
        'certificate_number' => 'nullable|string|max:50',
        'certificate_expiry' => 'nullable|date',
        'pickup_location' => 'nullable|string|max:255',
        'preferred_instructor_id' => 'nullable|integer|exists:instructors,id',
        'is_problematic' => 'boolean',
        'language' => 'nullable|in:es,en',
    ];

    /**
     * The validated PROFILE_RULES values ready to be saved (missing keys become null / false).
     */
    public static function profileData(array $validated): array
    {
        $data = [];
        foreach (array_keys(self::PROFILE_RULES) as $key) {
            $data[$key] = $validated[$key] ?? null;
        }
        $data['is_problematic'] = (bool) ($validated['is_problematic'] ?? false);
        $data['language'] = $validated['language'] ?? config('app.default_language');

        return $data;
    }

    /**
     * Get the licenses for the student.
     */
    public function licenses()
    {
        return $this->hasMany(StudentLicense::class);
    }

    /**
     * Get the active license for the student.
     */
    public function activeLicense()
    {
        return $this->hasOne(StudentLicense::class)->where('is_active', true);
    }

    /**
     * Get the payments for the student.
     */
    public function payments()
    {
        return $this->hasMany(StudentPayment::class)->orderBy('payment_date', 'desc');
    }

    /**
     * Additional packages bought after enrollment (oldest first): lines of the invoices that count,
     * so voided and deleted invoices are left out of every balance.
     */
    public function charges()
    {
        return $this->hasMany(StudentCharge::class)
            ->whereHas('invoice', fn ($q) => $q->whereNull('voided_at'))
            ->orderBy('charge_date')->orderBy('id');
    }

    /**
     * Internal notes about the student (newest first).
     */
    public function notes()
    {
        return $this->hasMany(StudentNote::class)->latest()->orderByDesc('id');
    }

    public function preferredInstructor()
    {
        return $this->belongsTo(Instructor::class, 'preferred_instructor_id');
    }

    /**
     * Package (driving hours) the student purchased.
     */
    public function packageModel()
    {
        return $this->belongsTo(Package::class, 'package_id');
    }

    /**
     * Driving lessons booked for the student.
     */
    public function lessons()
    {
        return $this->hasMany(Lesson::class);
    }

    /**
     * Snapshot a catalog package onto the student (purchase): name, price and lessons are
     * copied, so later changes to the package only affect new purchases.
     * Previous payments and additional packages (charges) are kept; the debt is recalculated.
     */
    public function purchasePackage(Package $package, ?float $price = null): void
    {
        $extraAmount = $this->exists ? (float) $this->charges()->sum('amount') : 0;
        $extraLessons = $this->exists ? (int) $this->charges()->sum('lessons') : 0;
        // $price: price after discounts (Ledger); by default today's catalog price
        $total = round(($price ?? $package->currentPrice()) + $extraAmount, 2);
        $debt = max(0, $total - (float) $this->paid_amount);

        $this->fill([
            'package_id' => $package->id,
            'package' => $package->name,
            'package_lessons' => $package->lessons + $extraLessons,
            'plan_cost' => $total,
            'debt_amount' => $debt,
            'status' => $debt > 0 ? 'active' : 'al_dia',
        ]);
    }

    /**
     * Additional invoices (oldest first). Each one has one or more charges (lines).
     */
    public function invoices()
    {
        return $this->hasMany(StudentInvoice::class)->orderBy('invoice_date')->orderBy('id');
    }

    /**
     * New invoice with one or more lines. $lines: [['package' => Package, 'quantity' => int,
     * 'discount_type' => ?string, 'discount_value' => ?float], ...], billed at today's package price.
     * Lines already priced (with 'amount', see InvoicePricing) are stored as they come.
     * $discount: ['type' => ?string, 'value' => ?float] on the invoice total.
     * The totals go to the debt and the lessons to the lessons available. The caller saves the student.
     */
    public function addInvoice(array $lines, string $date, ?string $notes = null, array $discount = []): StudentInvoice
    {
        if (!array_key_exists('amount', $lines[0] ?? [])) {
            $lines = array_map(fn ($l) => $l + ['unit_price' => $l['package']->currentPrice()], $lines);
            $priced = \App\Support\InvoicePricing::price($lines, $discount['type'] ?? null, $discount['value'] ?? null);
            $lines = $priced['lines'];
        }

        $invoice = $this->invoices()->create([
            'invoice_date' => $date,
            'notes' => $notes,
            'discount_type' => ($discount['type'] ?? null) && (float) ($discount['value'] ?? 0) > 0 ? $discount['type'] : null,
            'discount_value' => ($discount['type'] ?? null) && (float) ($discount['value'] ?? 0) > 0 ? $discount['value'] : null,
            'discount_amount' => round(array_sum(array_column($lines, 'invoice_discount_share')), 2),
        ]);

        foreach ($lines as $line) {
            /** @var Package $package */
            $package = $line['package'];
            $quantity = max(1, (int) $line['quantity']);
            $hasDiscount = ($line['discount_amount'] ?? 0) > 0;

            $invoice->charges()->create([
                'student_id' => $this->id,
                'package_id' => $package->id,
                'description' => $package->name,
                'quantity' => $quantity,
                'unit_price' => $line['unit_price'],
                'discount_type' => $hasDiscount ? $line['discount_type'] : null,
                'discount_value' => $hasDiscount ? $line['discount_value'] : null,
                'discount_amount' => $line['discount_amount'] ?? 0,
                'invoice_discount_share' => $line['invoice_discount_share'] ?? 0,
                'lessons' => $package->lessons * $quantity,
                'amount' => $line['amount'],
                'charge_date' => $date,
            ]);
        }

        $invoice->load('charges');
        $this->applyInvoice($invoice, 1);

        return $invoice;
    }

    /**
     * Add (+1) or take away (-1) an invoice's total and lessons from the student's account
     * (voiding or deleting an invoice takes it away). The caller saves the student.
     */
    public function applyInvoice(StudentInvoice $invoice, int $sign): void
    {
        $this->plan_cost = max(0, round((float) $this->plan_cost + $sign * $invoice->total(), 2));
        $this->package_lessons = max(0, (int) $this->package_lessons + $sign * $invoice->lessonsTotal());
        $this->debt_amount = max(0, round((float) $this->plan_cost - (float) $this->paid_amount, 2));
        $this->status = $this->debt_amount > 0 ? 'active' : 'al_dia';
    }

    /**
     * Services bought that leave something to schedule, by package: the enrollment package and every
     * invoice line whose catalog package has $flag (includes_prelicensing, includes_road_test_appointment,
     * includes_road_test_car), one per unit. [['name' => ..., 'count' => n], ...]
     */
    public function servicePacks(string $flag): array
    {
        $packs = [];
        if ($this->package_id && $this->packageModel?->{$flag}) {
            $packs[] = ['name' => $this->package, 'count' => 1];
        }
        foreach ($this->charges as $c) {
            if ($c->package?->{$flag}) {
                $packs[] = ['name' => $c->description, 'count' => max(1, (int) $c->quantity)];
            }
        }

        return $packs;
    }

    /** Pre-Licensing classes (5 h) bought, by package. */
    public function preLicensingPacks(): array
    {
        return $this->servicePacks('includes_prelicensing');
    }

    public function preLicensingBought(): int
    {
        return array_sum(array_column($this->preLicensingPacks(), 'count'));
    }

    /**
     * Minutes already used from the package (booked, completed or missed lessons).
     */
    public function usedLessonMinutes(): int
    {
        return (int) $this->lessons()->usingPackage()->sum('duration_minutes');
    }

    /**
     * Shape used by the admin dashboard JS.
     * Pass $usedMinutes to avoid an extra query when it was preloaded.
     */
    public function toDashboardArray(?int $usedMinutes = null): array
    {
        $activeLicense = $this->relationLoaded('licenses')
            ? $this->licenses->firstWhere('is_active', true)
            : $this->activeLicense;
        return [
            'id' => 'EST-' . str_pad($this->id, 3, '0', STR_PAD_LEFT),
            'db_id' => $this->id,
            'date' => $this->created_at->format('Y-m-d'),
            'name' => $this->first_name . ' ' . $this->last_name,
            'first_name' => $this->first_name,
            'middle_name' => $this->middle_name,
            'last_name' => $this->last_name,
            'birth_date' => $this->birth_date,
            'gender' => $this->gender,
            'address' => $this->address,
            'city' => $this->city,
            'state' => $this->state,
            'zip_code' => $this->zip_code,
            'phone' => $this->phone,
            'email' => $this->email,
            'contract_number' => $this->contract_number,
            'plan' => $this->package,
            'package_id' => $this->package_id,
            // Lessons bought (copy taken at purchase time, not affected by later catalog changes)
            'package_lessons' => (int) $this->package_lessons,
            'used_minutes' => $usedMinutes ?? $this->usedLessonMinutes(),
            'cost' => (float) $this->plan_cost,
            'paid' => (float) $this->paid_amount,
            'debt' => (float) $this->debt_amount,
            'transmission' => $this->transmission,
            'status' => $this->debt_amount > 0 ? 'Activo' : 'Al Día',
            'height' => $this->height,
            'eye_color' => $this->eye_color,
            'is_organ_donor' => (bool) $this->is_organ_donor,
            'student_photo_url' => $this->student_photo_url,
            'suffix' => $this->suffix,
            'apt' => $this->apt,
            'other_phone' => $this->other_phone,
            'other_phone_desc' => $this->other_phone_desc,
            'secondary_email' => $this->secondary_email,
            'parent_name' => $this->parent_name,
            'parent_phone' => $this->parent_phone,
            'high_school' => $this->high_school,
            'restrictions' => $this->restrictions,
            'endorsements' => $this->endorsements,
            'certificate_number' => $this->certificate_number,
            'certificate_expiry' => $this->certificate_expiry ? substr((string) $this->certificate_expiry, 0, 10) : null,
            'pickup_location' => $this->pickup_location,
            'preferred_instructor_id' => $this->preferred_instructor_id,
            'is_problematic' => (bool) $this->is_problematic,
            'language' => $this->language ?: config('app.default_language'),
            'notes' => $this->notes->map->toDashboardArray()->values()->all(),
            // Additional packages (cost and package_lessons above already include them)
            'charges' => $this->charges->map->toDashboardArray()->values()->all(),
            // Pre-Licensing classes bought (booked ones are counted from the lessons)
            'prelicensing' => $this->preLicensingPacks(),
            // Road Test Appointment / Car for the Road Test bought (each one leaves a Road Test to schedule)
            'road_test_appointment' => $this->servicePacks('includes_road_test_appointment'),
            'road_test_car' => $this->servicePacks('includes_road_test_car'),
            // Additional invoices that are shown (active and voided; deleted ones never)
            'invoices' => $this->invoices->map->toDashboardArray()->values()->all(),
            'license' => $activeLicense ? [
                'license_number' => $activeLicense->license_number,
                'expiration_date' => $activeLicense->expiration_date,
                'license_class' => $activeLicense->license_class,
                'license_photo_url' => $activeLicense->license_photo_url,
                'license_photo_back_url' => $activeLicense->license_photo_back_url,
            ] : null,
        ];
    }
}
