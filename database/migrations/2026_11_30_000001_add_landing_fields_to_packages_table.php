<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Website (landing) options for the package catalog:
 * - show_on_landing: listed on the public website (it must also be active).
 * - sort_order: position on the website (lower first; ties by price).
 * - is_featured + badge_text: highlighted card with a label on top ("Most Popular").
 * - is_individual_service + service_group: shown in "Individual Services", grouped in cards.
 * - is_on_sale + sale_price + sale_starts_on/sale_ends_on: special price, optionally for a period.
 *   While it applies it is also the price charged when the package is assigned to a student.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->boolean('show_on_landing')->default(true)->after('is_active');
            $table->unsignedSmallInteger('sort_order')->default(0)->after('show_on_landing');
            $table->boolean('is_featured')->default(false)->after('sort_order');
            $table->string('badge_text', 40)->nullable()->after('is_featured');
            $table->boolean('is_individual_service')->default(false)->after('badge_text');
            $table->string('service_group', 60)->nullable()->after('is_individual_service');
            $table->boolean('is_on_sale')->default(false)->after('service_group');
            $table->decimal('sale_price', 8, 2)->nullable()->after('is_on_sale');
            $table->date('sale_starts_on')->nullable()->after('sale_price');
            $table->date('sale_ends_on')->nullable()->after('sale_starts_on');
        });
    }

    public function down(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->dropColumn([
                'show_on_landing', 'sort_order', 'is_featured', 'badge_text', 'is_individual_service', 'service_group',
                'is_on_sale', 'sale_price', 'sale_starts_on', 'sale_ends_on',
            ]);
        });
    }
};
