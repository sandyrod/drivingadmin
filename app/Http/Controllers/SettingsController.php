<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use Illuminate\Http\Request;

/**
 * Configuration screen.
 */
class SettingsController extends Controller
{
    /** Sheets of the Google Sheets simulator whose columns can be hidden. */
    public const SHEETS = ['students', 'instructors', 'vehicles', 'reviews', 'payments'];

    /**
     * Columns hidden in each sheet of the Google Sheets simulator (shared by every user).
     * hidden: { students: ['phone', ...], ... } — ids of the columns to hide.
     */
    public function updateSheetColumns(Request $request)
    {
        $validated = $request->validate([
            'hidden' => 'present|array',
            'hidden.*' => 'array',
            'hidden.*.*' => 'string|max:40|regex:/^[a-z_]+$/',
        ]);

        $hidden = [];
        foreach (self::SHEETS as $sheet) {
            $hidden[$sheet] = array_values(array_unique($validated['hidden'][$sheet] ?? []));
        }
        Setting::put(Setting::SHEET_HIDDEN_COLUMNS, $hidden);

        return response()->json(['success' => true, 'hidden' => $hidden]);
    }
}
