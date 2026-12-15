<?php

namespace App\Support;

/**
 * Invoice math: line discounts, discount on the invoice total and how it is shared among the lines.
 *
 * A discount is a percentage (0–100) or a fixed amount; it never goes over what it discounts.
 * The invoice discount is shared among the lines in proportion to their subtotal (the last line
 * takes the rounding cents), so each line's net amount adds up exactly to the invoice total.
 */
class InvoicePricing
{
    public const PERCENT = 'percent';
    public const AMOUNT = 'amount';
    public const TYPES = [self::PERCENT, self::AMOUNT];

    /** Amount discounted from $base. */
    public static function discount(float $base, ?string $type, $value): float
    {
        $value = (float) $value;
        if ($base <= 0 || $value <= 0 || !in_array($type, self::TYPES, true)) {
            return 0.0;
        }

        $amount = $type === self::PERCENT ? $base * min(100, $value) / 100 : $value;

        return round(min($base, $amount), 2);
    }

    /**
     * $lines: [['unit_price' => float, 'quantity' => int, 'discount_type' => ?string, 'discount_value' => ?float] + anything]
     * Returns the lines with gross, discount_amount, subtotal, invoice_discount_share and amount (net),
     * plus the invoice subtotal, discount_amount and total.
     */
    public static function price(array $lines, ?string $discountType = null, $discountValue = null): array
    {
        foreach ($lines as &$l) {
            $l['quantity'] = max(1, (int) ($l['quantity'] ?? 1));
            $l['gross'] = round((float) $l['unit_price'] * $l['quantity'], 2);
            $l['discount_amount'] = self::discount($l['gross'], $l['discount_type'] ?? null, $l['discount_value'] ?? null);
            $l['subtotal'] = round($l['gross'] - $l['discount_amount'], 2);
        }
        unset($l);

        $subtotal = round(array_sum(array_column($lines, 'subtotal')), 2);
        $invoiceDiscount = self::discount($subtotal, $discountType, $discountValue);

        $left = $invoiceDiscount;
        $last = count($lines) - 1;
        foreach ($lines as $i => &$l) {
            $share = $i === $last ? $left : ($subtotal > 0 ? round($invoiceDiscount * $l['subtotal'] / $subtotal, 2) : 0.0);
            $share = min($share, $l['subtotal']);
            $l['invoice_discount_share'] = round($share, 2);
            $l['amount'] = round($l['subtotal'] - $share, 2);
            $left = round($left - $share, 2);
        }
        unset($l);

        return [
            'lines' => $lines,
            'subtotal' => $subtotal,
            'discount_amount' => $invoiceDiscount,
            'total' => round(array_sum(array_column($lines, 'amount')), 2),
        ];
    }

    /** "10%" or "$15.00" for a discount as entered. */
    public static function label(?string $type, $value): string
    {
        return $type === self::PERCENT
            ? rtrim(rtrim(number_format((float) $value, 2), '0'), '.') . '%'
            : '$' . number_format((float) $value, 2);
    }
}
