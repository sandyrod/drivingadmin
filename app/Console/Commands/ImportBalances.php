<?php

namespace App\Console\Commands;

use App\Models\Student;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sets each student's current debt from the old system's "Receipt Ledger" CSV.
 *
 * The debt is taken from the student's latest non-void receipt as Total − Payment
 * (the "Balance" column is unreliable: from 07/2026 it shows 0.00 on partial payments).
 * The difference with the debt in the system is recorded as an "Ajuste de saldo" charge,
 * so the Ledger and invoices stay consistent. Running it again changes nothing.
 */
class ImportBalances extends Command
{
    protected $signature = 'students:import-balances
        {file=storage/app/imports/receipt-ledger.csv : Ruta al CSV del Receipt Ledger}
        {--apply : Guarda los cambios (sin esta opción solo muestra lo que haría)}';

    protected $description = 'Actualiza la deuda de cada estudiante según el Receipt Ledger del sistema anterior';

    public function handle(): int
    {
        $path = $this->argument('file');
        if (!is_file($path)) {
            $path = base_path($path);
        }
        if (!is_file($path)) {
            $this->error("No se encontró el archivo: {$this->argument('file')}");
            return self::FAILURE;
        }

        $receipts = $this->readReceipts($path);
        if (empty($receipts)) {
            $this->error('No se encontraron recibos en el archivo (¿falta la fila de encabezado "Date"?).');
            return self::FAILURE;
        }

        [$byKey, $bySortedKey] = $this->studentIndex();

        // Latest receipt per student (several spellings of a name can point to the same student)
        $latest = [];
        $unmatched = [];
        $ambiguous = [];
        foreach ($receipts as $r) {
            $ids = $byKey[$this->norm($r['name'])] ?? $bySortedKey[$this->sortedNorm($r['name'])] ?? [];
            $ids = array_values(array_unique($ids));
            if (count($ids) === 0) {
                $unmatched[$r['name']] = $r;
                continue;
            }
            if (count($ids) > 1) {
                $ambiguous[$r['name']] = $ids;
                continue;
            }
            $id = $ids[0];
            if (!isset($latest[$id]) || $this->isLater($r, $latest[$id])) {
                $latest[$id] = $r;
            }
        }

        $apply = (bool) $this->option('apply');
        $today = now()->toDateString();
        $rows = [];
        $changed = 0;

        DB::beginTransaction();
        try {
            $students = Student::whereIn('id', array_keys($latest))->lockForUpdate()->get()->keyBy('id');
            foreach ($latest as $id => $r) {
                $student = $students[$id];
                $target = $r['debt'];
                // Raw balance (can be negative when there is credit), so the result is exactly $target
                $raw = round((float) $student->plan_cost - (float) $student->paid_amount, 2);
                $adjust = round($target - $raw, 2);
                $before = (float) $student->debt_amount;

                $rows[] = [
                    $student->id,
                    trim($student->first_name . ' ' . $student->last_name),
                    $r['name'],
                    $r['date'],
                    $r['receipt'],
                    number_format($before, 2, '.', ''),
                    number_format($target, 2, '.', ''),
                    number_format($adjust, 2, '.', ''),
                ];

                if (abs($adjust) < 0.005) {
                    continue;
                }
                $changed++;

                if ($apply) {
                    $invoice = $student->invoices()->create([
                        'invoice_date' => $today,
                        'notes' => "Saldo según recibo #{$r['receipt']} del " . Carbon::parse($r['date'])->format('m/d/Y')
                            . ': $' . number_format($target, 2) . '. Deuda anterior en el sistema: $' . number_format($before, 2) . '.',
                    ]);
                    $invoice->charges()->create([
                        'student_id' => $student->id,
                        'package_id' => null,
                        'description' => 'Ajuste de saldo (Receipt Ledger)',
                        'quantity' => 1,
                        'unit_price' => $adjust,
                        'lessons' => 0,
                        'amount' => $adjust,
                        'charge_date' => $today,
                    ]);
                    $student->plan_cost = round((float) $student->plan_cost + $adjust, 2);
                    $student->debt_amount = max(0, round((float) $student->plan_cost - (float) $student->paid_amount, 2));
                    $student->status = $student->debt_amount > 0 ? 'active' : 'al_dia';
                    $student->save();
                }
            }

            $apply ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('Error: ' . $e->getMessage() . ' — no se guardó ningún cambio.');
            return self::FAILURE;
        }

        // Only the students whose debt changes, biggest differences first
        $changes = array_values(array_filter($rows, fn ($row) => abs((float) $row[7]) >= 0.005));
        usort($changes, fn ($a, $b) => abs((float) $b[7]) <=> abs((float) $a[7]));
        if ($changes) {
            $this->table(['ID', 'Estudiante', 'Nombre en el ledger', 'Último recibo', 'Recibo #', 'Deuda actual', 'Deuda nueva', 'Ajuste'], $changes);
        }

        foreach ($ambiguous as $name => $ids) {
            $this->warn("Ambiguo (no se tocó): \"{$name}\" coincide con los estudiantes " . implode(', ', $ids));
        }
        $unmatchedWithDebt = array_filter($unmatched, fn ($r) => $r['debt'] > 0);
        foreach ($unmatchedWithDebt as $name => $r) {
            $this->line("<comment>Sin estudiante</comment> \"{$name}\" — deuda \${$r['debt']} (recibo #{$r['receipt']} del {$r['date']})");
        }

        $report = $this->writeReport($rows, $unmatched, $ambiguous);

        $this->newLine();
        $this->info(sprintf(
            '%s: %d estudiantes. Encontrados en el sistema: %d (ya correctos: %d). Nombres sin estudiante: %d (%d con deuda). Ambiguos: %d.',
            $apply ? 'Actualizados' : 'Se actualizarían',
            $changed,
            count($latest),
            count($latest) - $changed,
            count($unmatched),
            count($unmatchedWithDebt),
            count($ambiguous)
        ));
        $this->line("Reporte completo: {$report}");
        if (!$apply) {
            $this->comment('Simulación: no se guardó nada. Ejecuta de nuevo con --apply para aplicar los cambios.');
        }

        return self::SUCCESS;
    }

    /**
     * Receipts of the CSV: [name, date (Y-m-d), receipt, debt]. Void receipts are skipped.
     */
    private function readReceipts(string $path): array
    {
        $handle = fopen($path, 'r');
        $cols = null;
        $receipts = [];

        while (($row = fgetcsv($handle)) !== false) {
            $row = array_map(fn ($c) => trim((string) $c, " \t\xEF\xBB\xBF"), $row);
            if ($cols === null) {
                if (($row[0] ?? '') === 'Date') {
                    $cols = array_flip(array_filter($row, fn ($c) => $c !== ''));
                }
                continue;
            }

            $date = $this->date($row[$cols['Date']] ?? '');
            $name = trim(preg_replace('/\s+/', ' ', $row[$cols['Student Name']] ?? ''));
            if (!$date || $name === '') {
                continue; // totals and summary rows at the bottom
            }
            if (strtoupper($row[$cols['Void']] ?? '') === 'X') {
                continue;
            }

            $total = $this->money($row[$cols['Total']] ?? '');
            $payment = $this->money($row[$cols['Payment']] ?? '');
            $receipts[] = [
                'name' => $name,
                'date' => $date,
                'receipt' => $row[$cols['Receipt #']] ?? '',
                'debt' => max(0, round($total - $payment, 2)),
            ];
        }
        fclose($handle);

        return $receipts;
    }

    /**
     * Name lookups for the students in the system: "first middle last" and "first last",
     * exact (normalized) and with the words in any order.
     */
    private function studentIndex(): array
    {
        $byKey = [];
        $bySorted = [];
        Student::query()->select('id', 'first_name', 'middle_name', 'last_name')->orderBy('id')
            ->each(function (Student $s) use (&$byKey, &$bySorted) {
                $variants = array_unique([
                    "{$s->first_name} {$s->middle_name} {$s->last_name}",
                    "{$s->first_name} {$s->last_name}",
                ]);
                foreach ($variants as $v) {
                    if ($this->norm($v) === '') {
                        continue;
                    }
                    $byKey[$this->norm($v)][] = $s->id;
                    $bySorted[$this->sortedNorm($v)][] = $s->id;
                }
            });

        return [$byKey, $bySorted];
    }

    private function writeReport(array $rows, array $unmatched, array $ambiguous): string
    {
        $file = 'imports/balances-report-' . now()->format('Ymd-His') . '.csv';
        $full = storage_path('app/' . $file);
        if (!is_dir(dirname($full))) {
            mkdir(dirname($full), 0775, true);
        }

        $out = fopen($full, 'w');
        fputcsv($out, ['Resultado', 'ID', 'Estudiante', 'Nombre en el ledger', 'Último recibo', 'Recibo #', 'Deuda actual', 'Deuda nueva', 'Ajuste']);
        foreach ($rows as $row) {
            fputcsv($out, array_merge([abs((float) $row[7]) >= 0.005 ? 'Ajustado' : 'Sin cambio'], $row));
        }
        foreach ($ambiguous as $name => $ids) {
            fputcsv($out, ['Ambiguo', implode(' / ', $ids), '', $name, '', '', '', '', '']);
        }
        foreach ($unmatched as $name => $r) {
            fputcsv($out, ['Sin estudiante', '', '', $name, $r['date'], $r['receipt'], '', number_format($r['debt'], 2, '.', ''), '']);
        }
        fclose($out);

        return $full;
    }

    private function isLater(array $a, array $b): bool
    {
        return [$a['date'], (int) $a['receipt']] > [$b['date'], (int) $b['receipt']];
    }

    private function norm(string $value): string
    {
        $value = strtolower(Str::ascii($value));
        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z]+/', ' ', $value)));
    }

    private function sortedNorm(string $value): string
    {
        $words = explode(' ', $this->norm($value));
        sort($words);
        return implode(' ', $words);
    }

    private function money(string $value): float
    {
        return (float) str_replace([',', '$', ' '], '', $value);
    }

    private function date(string $value): ?string
    {
        try {
            return $value === '' ? null : Carbon::createFromFormat('!m/d/Y', $value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
