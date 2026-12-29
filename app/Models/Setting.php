<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * System configuration (key → JSON value), shared by every user.
 */
class Setting extends Model
{
    /** Hidden columns of each Google Sheets simulator sheet: ['students' => ['phone', ...], ...] */
    public const SHEET_HIDDEN_COLUMNS = 'sheet_hidden_columns';

    protected $fillable = ['key', 'value'];

    protected $casts = ['value' => 'array'];

    public static function get(string $key, $default = null)
    {
        return static::where('key', $key)->first()?->value ?? $default;
    }

    public static function put(string $key, $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value]);
    }
}
