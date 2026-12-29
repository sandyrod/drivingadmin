<?php

namespace App\Http\Controllers;

use App\Models\Lesson;
use App\Models\Package;
use App\Models\Student;
use App\Models\StudentCharge;
use App\Models\StudentInvoice;
use App\Support\InvoicePricing;
use App\Models\StudentLicense;
use App\Models\StudentPayment;
use App\Support\ImageUploads;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StudentController extends Controller
{
    /**
     * Display a listing of the resource (Dashboard view).
     */
    public function index()
    {
        // Load all students with active license relation
        $dbStudents = Student::with([
            'licenses' => function ($query) {
                $query->where('is_active', true);
            },
            'packageModel',
            'notes.user',
            'charges.invoice',
            'charges.package',
            'invoices.charges',
        ])->withSum(['lessons as used_minutes' => fn ($q) => $q->usingPackage()], 'duration_minutes')
            ->orderByDesc('id')   // newest students first
            ->get();

        // Map database records to the exact structure expected by the JS dashboard
        $students = $dbStudents->map(fn ($s) => $s->toDashboardArray((int) $s->used_minutes));

        // Load all instructors with active license and vehicleModel relations
        $dbInstructors = \App\Models\Instructor::with([
            'licenses' => function ($query) {
                $query->where('is_active', true);
            },
            'vehicleModel'
        ])->get();

        // Map database records to the structure expected by the JS mockup system
        $instructors = $dbInstructors->map(function ($ins) {
            $activeLicense = $ins->licenses->first();
            return [
                'id' => 'INS-' . str_pad($ins->id, 2, '0', STR_PAD_LEFT),
                'db_id' => $ins->id,
                'name' => $ins->first_name . ' ' . $ins->last_name,
                'first_name' => $ins->first_name,
                'middle_name' => $ins->middle_name,
                'last_name' => $ins->last_name,
                'birth_date' => $ins->birth_date,
                'gender' => $ins->gender,
                'address' => $ins->address,
                'city' => $ins->city,
                'state' => $ins->state,
                'zip_code' => $ins->zip_code,
                'phone' => $ins->phone,
                'email' => $ins->email,
                'vehicle' => $ins->vehicleModel ? $ins->vehicleModel->brand : __('Sin Asignar'),
                'plate' => $ins->vehicleModel ? $ins->vehicleModel->plate : '-',
                'vehicle_id' => $ins->vehicle_id,
                'transmission' => $ins->transmission ?? 'Automático',
                'language' => $ins->language ?: config('app.default_language'),
                ...$ins->scheduleArray(),
                'status' => $ins->status ?? 'Disponible',
                'height' => $ins->height,
                'eye_color' => $ins->eye_color,
                'is_organ_donor' => (bool) $ins->is_organ_donor,
                'instructor_photo_url' => $ins->instructor_photo_url,
                'license_text' => $activeLicense ? ($activeLicense->license_class . ' (' . $activeLicense->license_number . ')') : 'NYS DMV Certified',
                'license' => $activeLicense ? [
                    'license_number' => $activeLicense->license_number,
                    'expiration_date' => $activeLicense->expiration_date,
                    'license_class' => $activeLicense->license_class,
                    'license_photo_url' => $activeLicense->license_photo_url,
                    'license_photo_back_url' => $activeLicense->license_photo_back_url,
                ] : null
            ];
        });

        // Load all vehicles
        $dbVehicles = \App\Models\Vehicle::all();
        $vehicles = $dbVehicles->map(function ($v) {
            return [
                'id' => 'VEH-' . str_pad($v->id, 2, '0', STR_PAD_LEFT),
                'db_id' => $v->id,
                'brand' => $v->brand,
                'plate' => $v->plate,
                'transmission' => $v->transmission,
                'status' => $v->status,
            ];
        });

        // Load all reviews (evaluations)
        $dbReviews = \App\Models\Review::with('instructorModel')->get();
        $reviews = $dbReviews->map(fn ($r) => \App\Http\Controllers\ReviewController::toDashboardArray($r));

        // Load all payments (abonos)
        $payments = StudentPayment::with(['student', 'invoice'])->orderBy('payment_date', 'desc')->get()
            ->map->toDashboardArray();

        // Package catalog (active ones are offered for enrollment; all are shown in "Paquetes")
        $packages = Package::withCount('students')->orderByDesc('is_active')->orderBy('name')->get()
            ->map(fn ($p) => $p->toDashboardArray());

        // Scheduled driving lessons
        $lessons = Lesson::with(['student', 'instructor', 'vehicle'])
            ->orderBy('starts_at')
            ->get()
            ->map(fn ($l) => $l->toDashboardArray());

        // Pass mapping to view
        // Columns hidden in the Google Sheets simulator (Configuración)
        $sheetHiddenColumns = \App\Models\Setting::get(\App\Models\Setting::SHEET_HIDDEN_COLUMNS, []);

        return view('driving', compact('students', 'instructors', 'vehicles', 'reviews', 'payments', 'packages', 'lessons', 'sheetHiddenColumns'));
    }

    /**
     * Store a newly created student (and optional permit) in database.
     */
    public function store(Request $request)
    {
        $this->normalizePermit($request);
        $validated = $request->validate([
            // Student details
            'first_name' => 'required|string|max:100',
            'middle_name' => 'nullable|string|max:100',
            'last_name' => 'required|string|max:100',
            'birth_date' => 'required|date',
            'gender' => 'required|string|max:1',
            'address' => 'required|string|max:255',
            'city' => 'required|string|max:100',
            'state' => 'required|string|max:100',
            'zip_code' => 'required|string|max:20',
            'phone' => 'required|string|max:30',
            'email' => 'required|email|max:255', // may repeat (e.g. siblings sharing a parent's email)
            'contract_number' => 'nullable|string|max:30|unique:students,contract_number',
            'height' => 'nullable|string|max:10',
            'eye_color' => 'nullable|string|max:30',
            'is_organ_donor' => 'boolean',
            'student_photo' => ImageUploads::RULE,
            'license_photo' => ImageUploads::RULE,
            'license_photo_back' => ImageUploads::RULE,

            // Enrollment details
            'package' => 'required|string|max:100',
            'transmission' => 'required|string|max:20',
            'paid_amount' => 'required|numeric|min:0',

            // License/Permit details (optional)
            'license_number' => ['nullable', 'string', 'max:50', $this->uniquePermitRule()],
            'expiration_date' => 'nullable|required_with:license_number|date',
            'license_class' => 'nullable|required_with:license_number|string|max:10',
        ] + Student::PROFILE_RULES);

        $package = Package::where('is_active', true)->where('name', $validated['package'])->first();
        if (!$package) {
            throw ValidationException::withMessages(['package' => __('Selecciona un paquete activo del catálogo.')]);
        }

        try {
            DB::beginTransaction();

            // Save images
            $student_photo_url = $this->saveImage($validated['student_photo'] ?? null, 'students', 'student_profile');

            // Create student
            $student = new Student([
                'contract_number' => $validated['contract_number'] ?? null,
                'first_name' => $validated['first_name'],
                'middle_name' => $validated['middle_name'] ?? null,
                'last_name' => $validated['last_name'],
                'birth_date' => $validated['birth_date'],
                'gender' => $validated['gender'],
                'address' => $validated['address'],
                'city' => $validated['city'],
                'state' => $validated['state'],
                'zip_code' => $validated['zip_code'],
                'phone' => $validated['phone'],
                'email' => $validated['email'],
                'height' => $validated['height'] ?? null,
                'eye_color' => $validated['eye_color'] ?? null,
                'is_organ_donor' => $request->boolean('is_organ_donor'),
                'student_photo_url' => $student_photo_url,
                'transmission' => $validated['transmission'],
                'paid_amount' => $validated['paid_amount'],
                ...Student::profileData($validated),
            ]);
            // Copies name, price and lessons of the package at purchase time
            $student->purchasePackage($package);
            $student->save();

            // Create license/permit if its number or any of its photos was given
            // (the photos may be uploaded before the permit number is known)
            $activeLicense = null;
            $license_photo_url = $this->saveImage($validated['license_photo'] ?? null, 'licenses', 'lic_front');
            $license_photo_back_url = $this->saveImage($validated['license_photo_back'] ?? null, 'licenses', 'lic_back');
            if (!empty($validated['license_number']) || $license_photo_url || $license_photo_back_url) {
                $activeLicense = StudentLicense::create([
                    'student_id' => $student->id,
                    'license_number' => $validated['license_number'] ?? null,
                    'expiration_date' => $validated['expiration_date'] ?? null,
                    'license_class' => $validated['license_class'] ?? null,
                    'license_photo_url' => $license_photo_url,
                    'license_photo_back_url' => $license_photo_back_url,
                    'is_active' => true,
                ]);
            }

            DB::commit();

            // Return formatted student back for JS rendering
            return response()->json([
                'success' => true,
                'student' => $student->refresh()->toDashboardArray(),
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error registrando estudiante: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => $this->errorMessage($e)
            ], 500);
        }
    }

    /**
     * Record a payment/abono for a student.
     */
    public function recordPayment(Request $request, $id)
    {
        $student = Student::findOrFail($id);

        $this->normalizePermit($request);
        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01|max:' . $student->debt_amount,
        ]);

        try {
            DB::beginTransaction();

            // Re-read with a row lock so two simultaneous payments can't overdraw the debt
            $student = Student::lockForUpdate()->findOrFail($id);
            if ($validated['amount'] > $student->debt_amount) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => __('El monto del abono no puede ser mayor a la deuda pendiente.')
                ], 422);
            }

            $amount = $validated['amount'];
            $student->paid_amount += $amount;
            $student->debt_amount -= $amount;

            if ($student->debt_amount <= 0) {
                $student->status = 'al_dia';
            }

            $student->save();

            DB::commit();

            return response()->json([
                'success' => true,
                'paid' => (float) $student->paid_amount,
                'debt' => (float) $student->debt_amount,
                'status' => $student->debt_amount > 0 ? 'Activo' : 'Al Día'
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => $this->errorMessage($e)
            ], 500);
        }
    }

    /**
     * Update the specified student in database.
     */
    public function update(Request $request, $id)
    {
        $student = Student::findOrFail($id);

        $validated = $request->validate([
            // Student details
            'first_name' => 'required|string|max:100',
            'middle_name' => 'nullable|string|max:100',
            'last_name' => 'required|string|max:100',
            'birth_date' => 'required|date',
            'gender' => 'required|string|max:1',
            'address' => 'required|string|max:255',
            'city' => 'required|string|max:100',
            'state' => 'required|string|max:100',
            'zip_code' => 'required|string|max:20',
            'phone' => 'required|string|max:30',
            'email' => 'required|email|max:255',
            'contract_number' => 'nullable|string|max:30|unique:students,contract_number,' . $id,
            'height' => 'nullable|string|max:10',
            'eye_color' => 'nullable|string|max:30',
            'is_organ_donor' => 'boolean',
            'student_photo' => ImageUploads::RULE,
            'license_photo' => ImageUploads::RULE,
            'license_photo_back' => ImageUploads::RULE,

            // Enrollment details
            'package' => 'required|string|max:100',
            'transmission' => 'required|string|max:20',
            'paid_amount' => 'required|numeric|min:0',

            // License/Permit details (optional)
            'license_number' => ['nullable', 'string', 'max:50', $this->uniquePermitRule($student->id)],
            'expiration_date' => 'nullable|required_with:license_number|date',
            'license_class' => 'nullable|required_with:license_number|string|max:10',
        ] + Student::PROFILE_RULES);

        // Same package as before -> keep the price/lessons it was bought with.
        // Different package -> it must be an active catalog package (new purchase).
        $newPackage = null;
        if ($validated['package'] !== $student->package) {
            $newPackage = Package::where('is_active', true)->where('name', $validated['package'])->first();
            if (!$newPackage) {
                throw ValidationException::withMessages(['package' => __('Selecciona un paquete activo del catálogo.')]);
            }
        }

        try {
            DB::beginTransaction();

            // Update student photo
            $studentPhotoVal = $request->input('student_photo');
            $student_photo_url = $student->student_photo_url;
            
            if ($studentPhotoVal !== $student->student_photo_url) {
                if (empty($studentPhotoVal)) {
                    $this->deleteOldImage($student->student_photo_url);
                    $student_photo_url = null;
                } else if (str_starts_with($studentPhotoVal, 'data:image/')) {
                    $this->deleteOldImage($student->student_photo_url);
                    $student_photo_url = $this->saveImage($studentPhotoVal, 'students', 'student_profile');
                }
            }

            $student->update([
                'contract_number' => $validated['contract_number'] ?? null,
                'first_name' => $validated['first_name'],
                'middle_name' => $validated['middle_name'] ?? null,
                'last_name' => $validated['last_name'],
                'birth_date' => $validated['birth_date'],
                'gender' => $validated['gender'],
                'address' => $validated['address'],
                'city' => $validated['city'],
                'state' => $validated['state'],
                'zip_code' => $validated['zip_code'],
                'phone' => $validated['phone'],
                'email' => $validated['email'],
                'height' => $validated['height'] ?? null,
                'eye_color' => $validated['eye_color'] ?? null,
                'is_organ_donor' => $request->boolean('is_organ_donor'),
                'student_photo_url' => $student_photo_url,
                'transmission' => $validated['transmission'],
                'paid_amount' => $validated['paid_amount'],
                ...Student::profileData($validated),
            ]);

            if ($newPackage) {
                $student->purchasePackage($newPackage);
            } else {
                $debt = max(0, (float) $student->plan_cost - (float) $student->paid_amount);
                $student->debt_amount = $debt;
                $student->status = $debt > 0 ? 'active' : 'al_dia';
            }
            $student->save();

            // Update or create license
            $activeLicense = $student->activeLicense;
            $licPhotoVal = $request->input('license_photo');
            $licPhotoBackVal = $request->input('license_photo_back');
            // The permit is kept while it has a number or a photo (photos may come before the number)
            if (!empty($validated['license_number']) || !empty($licPhotoVal) || !empty($licPhotoBackVal)) {
                // Old inactive rows of this same student with that number would clash with the unique index
                if (!empty($validated['license_number'])) {
                    $student->licenses()->where('license_number', $validated['license_number'])
                        ->where('is_active', false)->delete();
                }

                $license_photo_url = $activeLicense ? $activeLicense->license_photo_url : null;
                $license_photo_back_url = $activeLicense ? $activeLicense->license_photo_back_url : null;
                
                // Front photo change
                if ($activeLicense && $licPhotoVal !== $activeLicense->license_photo_url) {
                    if (empty($licPhotoVal)) {
                        $this->deleteOldImage($activeLicense->license_photo_url);
                        $license_photo_url = null;
                    } else if (str_starts_with($licPhotoVal, 'data:image/')) {
                        $this->deleteOldImage($activeLicense->license_photo_url);
                        $license_photo_url = $this->saveImage($licPhotoVal, 'licenses', 'lic_front');
                    }
                } else if (!$activeLicense && !empty($licPhotoVal)) {
                    $license_photo_url = $this->saveImage($licPhotoVal, 'licenses', 'lic_front');
                }
                
                // Back photo change
                if ($activeLicense && $licPhotoBackVal !== $activeLicense->license_photo_back_url) {
                    if (empty($licPhotoBackVal)) {
                        $this->deleteOldImage($activeLicense->license_photo_back_url);
                        $license_photo_back_url = null;
                    } else if (str_starts_with($licPhotoBackVal, 'data:image/')) {
                        $this->deleteOldImage($activeLicense->license_photo_back_url);
                        $license_photo_back_url = $this->saveImage($licPhotoBackVal, 'licenses', 'lic_back');
                    }
                } else if (!$activeLicense && !empty($licPhotoBackVal)) {
                    $license_photo_back_url = $this->saveImage($licPhotoBackVal, 'licenses', 'lic_back');
                }

                if ($activeLicense) {
                    $activeLicense->update([
                        'license_number' => $validated['license_number'] ?? null,
                        'expiration_date' => $validated['expiration_date'] ?? null,
                        'license_class' => $validated['license_class'] ?? null,
                        'license_photo_url' => $license_photo_url,
                        'license_photo_back_url' => $license_photo_back_url,
                    ]);
                } else {
                    $activeLicense = StudentLicense::create([
                        'student_id' => $student->id,
                        'license_number' => $validated['license_number'] ?? null,
                        'expiration_date' => $validated['expiration_date'] ?? null,
                        'license_class' => $validated['license_class'] ?? null,
                        'license_photo_url' => $license_photo_url,
                        'license_photo_back_url' => $license_photo_back_url,
                        'is_active' => true,
                    ]);
                }
            } else {
                if ($activeLicense) {
                    $this->deleteOldImage($activeLicense->license_photo_url);
                    $this->deleteOldImage($activeLicense->license_photo_back_url);
                    // Removing the permit frees its number for other students
                    $activeLicense->delete();
                    $activeLicense = null;
                }
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'student' => $student->refresh()->toDashboardArray(),
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error actualizando estudiante: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => $this->errorMessage($e)
            ], 500);
        }
    }

    /**
     * Remove the specified student (soft-delete).
     */
    public function destroy($id)
    {
        try {
            $student = Student::findOrFail($id);
            $student->delete();

            return response()->json([
                'success' => true,
                'message' => __('Estudiante eliminado con éxito.')
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $this->errorMessage($e)
            ], 500);
        }
    }

    /**
     * Store a newly registered student payment (abono).
     */
    public function storePayment(Request $request)
    {
        $validated = $request->validate([
            'student_id' => 'required|exists:students,id',
            'amount' => 'required|numeric|min:0.01',
            'payment_method' => 'required|string|max:50',
            'payment_date' => 'required|date',
            'notes' => 'nullable|string',
            'student_invoice_id' => 'nullable|integer',
        ]);

        try {
            DB::beginTransaction();

            $student = Student::lockForUpdate()->findOrFail($validated['student_id']);

            // Applied to an invoice: it must be one of the student's that still counts
            $invoiceId = $validated['student_invoice_id'] ?? null;
            if ($invoiceId && !$student->invoices()->whereKey($invoiceId)->whereNull('voided_at')->exists()) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => __('Esa factura no existe o está anulada.')], 422);
            }

            if ($validated['amount'] > $student->debt_amount) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => __('El monto del abono no puede ser mayor a la deuda pendiente (:amount USD).', ['amount' => $student->debt_amount])
                ], 422);
            }

            // Update student balances
            $student->paid_amount += $validated['amount'];
            $student->debt_amount -= $validated['amount'];

            if ($student->debt_amount <= 0) {
                $student->status = 'al_dia';
            } else {
                $student->status = 'active';
            }
            $student->save();

            // Create payment record
            $payment = StudentPayment::create([
                'student_id' => $student->id,
                'student_invoice_id' => $invoiceId,
                'amount' => $validated['amount'],
                'payment_method' => $validated['payment_method'],
                'payment_date' => $validated['payment_date'],
                'remaining_debt' => $student->debt_amount,
                'notes' => $validated['notes'] ?? null,
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'payment' => $payment->load(['student', 'invoice'])->toDashboardArray(),
                'student' => [
                    'db_id' => $student->id,
                    'paid' => (float) $student->paid_amount,
                    'debt' => (float) $student->debt_amount,
                    'status' => $student->debt_amount > 0 ? 'Activo' : 'Al Día'
                ]
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error registrando abono: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => $this->errorMessage($e)
            ], 500);
        }
    }

    /**
     * Assign a package to a student that doesn't have one yet.
     * The package price becomes the plan cost; previous payments are kept.
     */
    public function assignPackage(Request $request, $id)
    {
        $validated = $request->validate([
            'package_id' => 'required|integer|exists:packages,id',
        ]);

        try {
            DB::beginTransaction();

            $student = Student::lockForUpdate()->findOrFail($id);

            if ($student->package_id) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => __('El estudiante ya tiene un paquete asignado. Para cambiarlo, edita su expediente.')
                ], 422);
            }

            $package = Package::where('is_active', true)->find($validated['package_id']);
            if (!$package) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => __('Ese paquete no está activo.')
                ], 422);
            }

            $student->purchasePackage($package);
            $student->save();

            DB::commit();

            return response()->json([
                'success' => true,
                'student' => $student->refresh()->toDashboardArray(),
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => $this->errorMessage($e)
            ], 500);
        }
    }

    /**
     * Ledger "+": bill one or more packages/services (each with its quantity) in one invoice.
     * With no package yet, the first unit of the first line becomes the enrollment package and
     * the rest (if any) goes to an additional invoice.
     */
    public function storeCharge(Request $request, $id)
    {
        // Older clients send a single package_id
        if (!$request->has('items') && $request->filled('package_id')) {
            $request->merge(['items' => [['package_id' => $request->input('package_id'), 'quantity' => 1]]]);
        }

        $today = now(config('app.school_timezone'))->toDateString();
        $validated = $request->validate([
            'items' => 'required|array|min:1|max:30',
            'items.*.package_id' => 'required|integer|exists:packages,id',
            'items.*.quantity' => 'nullable|integer|min:1|max:99',
            'items.*.discount_type' => ['nullable', Rule::in(InvoicePricing::TYPES)],
            'items.*.discount_value' => 'nullable|numeric|min:0|max:99999.99',
            'discount_type' => ['nullable', Rule::in(InvoicePricing::TYPES)],
            'discount_value' => 'nullable|numeric|min:0|max:99999.99',
            'charge_date' => 'required|date|before_or_equal:' . $today,
            'notes' => 'nullable|string|max:1000',
        ]);
        $this->checkPercent($validated['discount_type'] ?? null, $validated['discount_value'] ?? null, 'discount_value');

        $packages = Package::where('is_active', true)
            ->whereIn('id', collect($validated['items'])->pluck('package_id'))
            ->get()->keyBy('id');

        $lines = [];
        foreach ($validated['items'] as $i => $item) {
            $package = $packages->get($item['package_id']);
            if (!$package) {
                throw ValidationException::withMessages(["items.$i.package_id" => __('Ese paquete no está activo.')]);
            }
            $this->checkPercent($item['discount_type'] ?? null, $item['discount_value'] ?? null, "items.$i.discount_value");
            $lines[] = [
                'package' => $package,
                'quantity' => (int) ($item['quantity'] ?? 1),
                'unit_price' => $package->currentPrice(),
                'discount_type' => $item['discount_type'] ?? null,
                'discount_value' => $item['discount_value'] ?? null,
            ];
        }
        $discount = ['type' => $validated['discount_type'] ?? null, 'value' => $validated['discount_value'] ?? null];
        $lines = InvoicePricing::price($lines, $discount['type'], $discount['value'])['lines'];

        try {
            DB::beginTransaction();

            $student = Student::lockForUpdate()->findOrFail($id);

            if (!$student->package_id) {
                // One unit of the first line becomes the enrollment package, at its price after discounts
                $first = &$lines[0];
                $q = $first['quantity'];
                $unitNet = round($first['amount'] / $q, 2);
                $student->purchasePackage($first['package'], $unitNet);
                if ($q > 1) {
                    $first['discount_amount'] = round($first['discount_amount'] * ($q - 1) / $q, 2);
                    $first['amount'] = round($first['amount'] - $unitNet, 2);
                    $first['quantity'] = $q - 1;
                    $first['invoice_discount_share'] = max(0, round($first['unit_price'] * ($q - 1) - $first['discount_amount'] - $first['amount'], 2));
                } else {
                    $first['quantity'] = 0;
                }
                unset($first);
                $lines = array_values(array_filter($lines, fn ($l) => $l['quantity'] > 0));
            }

            $invoice = $lines
                ? $student->addInvoice($lines, $validated['charge_date'], $validated['notes'] ?? null, $discount)
                : null;
            $student->save();

            DB::commit();

            return response()->json([
                'success' => true,
                'invoice' => $invoice?->toDashboardArray(),
                'student' => $student->refresh()->toDashboardArray(),
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => $this->errorMessage($e)
            ], 500);
        }
    }

    /**
     * Void an additional invoice: it stays visible (marked VOID) but no longer counts in the balance,
     * nor do its lessons and services.
     */
    public function voidInvoice(Request $request, $id)
    {
        return $this->removeInvoice($request, $id, false);
    }

    /**
     * Delete an additional invoice (soft delete): it is not shown anywhere and doesn't count in the balance.
     * A voided invoice can be deleted too; its amount was already taken out of the balance.
     */
    public function destroyInvoice(Request $request, $id)
    {
        return $this->removeInvoice($request, $id, true);
    }

    private function removeInvoice(Request $request, $id, bool $delete)
    {
        try {
            DB::beginTransaction();

            $invoice = StudentInvoice::with('charges.package')->lockForUpdate()->findOrFail($id);
            $student = Student::withTrashed()->lockForUpdate()->findOrFail($invoice->student_id);

            if (!$delete && $invoice->isVoided()) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => __('La factura ya está anulada.')], 422);
            }

            // Deleting: its payments go too (soft delete) and stop counting as paid
            $deletedPayments = collect();
            if ($delete) {
                $deletedPayments = $invoice->payments()->get();
                if ($deletedPayments->isNotEmpty()) {
                    $student->paid_amount = max(0, round((float) $student->paid_amount - (float) $deletedPayments->sum('amount'), 2));
                }
            }

            if (!$invoice->isVoided()) {
                $error = $this->invoiceInUse($student, $invoice);
                if ($error) {
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => $error], 422);
                }
                $student->applyInvoice($invoice, -1);
            } else {
                $student->applyInvoice($invoice, 0);   // only recalculates the debt (paid may have changed)
            }
            $student->save();

            if ($delete) {
                foreach ($deletedPayments as $payment) {
                    $payment->update(['deleted_by' => $request->user()?->id]);
                    $payment->delete();
                }
                $invoice->update(['deleted_by' => $request->user()?->id]);
                $invoice->delete();
            } else {
                $invoice->update(['voided_at' => now(), 'voided_by' => $request->user()?->id]);
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'student' => Student::withTrashed()->findOrFail($student->id)->toDashboardArray(),
                'deleted_payment_ids' => $deletedPayments->pluck('id')->values(),
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => $this->errorMessage($e)], 500);
        }
    }

    /**
     * Without the invoice the student can't be left with more lessons (or Pre-Licensing classes)
     * booked than bought: those must be cancelled first. Returns the error or null.
     */
    private function invoiceInUse(Student $student, StudentInvoice $invoice): ?string
    {
        $lessonsLeft = (int) $student->package_lessons - $invoice->lessonsTotal();
        if ($invoice->lessonsTotal() > 0 && $student->usedLessonMinutes() > $lessonsLeft * Lesson::SLOT_MINUTES) {
            return __('No se puede: el estudiante ya usó o agendó clases de esta factura. Cancela esas clases primero.');
        }

        $pre = (int) $invoice->charges->filter(fn ($c) => $c->package?->includes_prelicensing)->sum(fn ($c) => max(1, (int) $c->quantity));
        if ($pre > 0) {
            $booked = $student->lessons()->active()->where('type', Lesson::TYPE_PRE_LICENSING)->count();
            if ($booked > $student->preLicensingBought() - $pre) {
                return __('No se puede: el estudiante ya agendó la clase Pre-Licensing de esta factura. Cancélala primero.');
            }
        }

        return null;
    }

    /** A percentage discount can't be over 100. */
    private function checkPercent(?string $type, $value, string $field): void
    {
        if ($type === InvoicePricing::PERCENT && (float) $value > 100) {
            throw ValidationException::withMessages([$field => __('El descuento no puede ser mayor a 100%.')]);
        }
    }

    /**
     * Print/Show receipt in HTML for print dialog.
     */
    public function printReceipt($id)
    {
        $payment = StudentPayment::with('student')->findOrFail($id);
        return view('receipt', compact('payment'));
    }

    /**
     * Student invoice: enrollment package and additional lines (price at purchase time), payments and balance.
     * It is generated from the student's record, so it always shows the current figures.
     */
    public function printInvoice($id)
    {
        $student = Student::withTrashed()->findOrFail($id);
        $payments = $student->payments()->orderBy('payment_date')->orderBy('id')->get();
        $charges = $student->charges()->get();

        // Amount paid at enrollment (it has no payment record of its own)
        $initialPayment = max(0, round((float) $student->paid_amount - (float) $payments->sum('amount'), 2));

        // Enrollment package (plan_cost / package_lessons include the additional lines) + additional ones
        $items = [[
            'date' => $student->created_at?->format('Y-m-d'),
            'description' => $student->package,
            'quantity' => 1,
            'lessons' => max(0, (int) $student->package_lessons - (int) $charges->sum('lessons')),
            'amount' => max(0, round((float) $student->plan_cost - (float) $charges->sum('amount'), 2)),
            'has_package' => (bool) $student->package_id,
        ]];
        foreach ($charges as $c) {
            $items[] = $this->invoiceItem($c) + ['number' => $c->number];
        }

        return view('invoice', [
            'student' => $student,
            'payments' => $payments,
            'initialPayment' => $initialPayment,
            'items' => $items,
            'number' => 'INV-' . str_pad($student->id, 4, '0', STR_PAD_LEFT),
            'invoice' => null,
        ]);
    }

    /**
     * Additional invoice: its lines and the student's current balance.
     */
    public function printAdditionalInvoice($id)
    {
        $invoice = StudentInvoice::with(['charges', 'voidedBy'])->findOrFail($id);   // deleted ones: 404
        $student = Student::withTrashed()->findOrFail($invoice->student_id);

        return view('invoice', [
            'student' => $student,
            'payments' => collect(),
            'initialPayment' => 0,
            // Lines before the invoice discount; the discount is shown in the totals
            'items' => $invoice->charges->map(fn ($c) => $this->invoiceItem($c, true))->all(),
            'number' => $invoice->number,
            'invoice' => $invoice,
        ]);
    }

    /**
     * One printed line. $beforeInvoiceDiscount: amount without the line's share of the invoice
     * discount (additional invoice, where that discount is shown in the totals); otherwise the net amount.
     */
    private function invoiceItem(StudentCharge $c, bool $beforeInvoiceDiscount = false): array
    {
        $quantity = max(1, (int) $c->quantity);
        $discount = (float) $c->discount_amount;

        return [
            'discount' => $discount > 0 ? InvoicePricing::label($c->discount_type, $c->discount_value) : null,
            'discount_amount' => $discount,
            'date' => $c->charge_date?->format('Y-m-d'),
            'description' => $c->description,
            'quantity' => $quantity,
            'unit_price' => (float) ($c->unit_price ?? round((float) $c->amount / $quantity, 2)),
            'lessons' => (int) $c->lessons,
            'amount' => round((float) $c->amount + ($beforeInvoiceDiscount ? (float) $c->invoice_discount_share : 0), 2),
            'has_package' => (bool) $c->package_id,
        ];
    }

    /**
     * Add an internal note to the student (returns all the student's notes).
     */
    public function storeNote(Request $request, $id)
    {
        $student = Student::findOrFail($id);
        $validated = $request->validate(['body' => 'required|string|max:2000']);

        $student->notes()->create(['body' => trim($validated['body']), 'user_id' => $request->user()?->id]);

        return response()->json([
            'success' => true,
            'notes' => $student->notes()->with('user')->get()->map->toDashboardArray()->values(),
        ]);
    }

    public function destroyNote($id, $noteId)
    {
        $student = Student::findOrFail($id);
        $student->notes()->whereKey($noteId)->firstOrFail()->delete();

        return response()->json([
            'success' => true,
            'notes' => $student->notes()->with('user')->get()->map->toDashboardArray()->values(),
        ]);
    }

    /**
     * Permit numbers are stored without spaces and in uppercase, so "ab 123" and "AB123" are the same permit.
     */
    private function normalizePermit(Request $request): void
    {
        if ($request->has('license_number')) {
            $permit = strtoupper(preg_replace('/\s+/', '', (string) $request->input('license_number')));
            $request->merge(['license_number' => $permit === '' ? null : $permit]);
        }
    }

    /**
     * A permit number may be empty, but it can't belong to another student (deleted ones included).
     */
    private function uniquePermitRule(?int $studentId = null): \Closure
    {
        return function ($attribute, $value, $fail) use ($studentId) {
            $owner = StudentLicense::where('license_number', $value)
                ->when($studentId, fn ($q) => $q->where('student_id', '!=', $studentId))
                ->first()?->student()->withTrashed()->first();

            if ($owner) {
                $replace = ['number' => $value, 'name' => trim($owner->first_name . ' ' . $owner->last_name)];
                $fail($owner->trashed()
                    ? __('El Permit Number :number ya está registrado para :name (estudiante eliminado).', $replace)
                    : __('El Permit Number :number ya está registrado para :name.', $replace));
            }
        };
    }

    private function saveImage($base64, $subfolder, $prefix)
    {
        return ImageUploads::store($base64, $subfolder, $prefix);
    }

    private function deleteOldImage($url)
    {
        ImageUploads::delete($url);
    }
}
