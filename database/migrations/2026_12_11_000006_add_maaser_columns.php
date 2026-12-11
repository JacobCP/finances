<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ma'aser (.specs/finances.md, build step 4).
     *
     * Rates are whole basis points: 1000 is 10%. A category's rate is its
     * default; a subcategory without one takes its parent's, and a top
     * category without one takes App\Support\Maaser::DEFAULT_RATE.
     *
     * An income entry can carry its own rate, a deduction (cents taken off
     * the income before ma'aser is figured, with a reason) or a custom
     * amount that replaces the figure altogether.
     *
     * Setting ma'aser aside and covering part of a payment out of a ma'aser
     * envelope are both envelope moves (kind `move`). `maaser_for_id` ties a
     * set-aside to its income and `covers_id` ties a covering move to the
     * payment it covers; each goes with the entry it points at.
     */
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->unsignedInteger('maaser_rate')->nullable();
        });

        Schema::table('envelopes', function (Blueprint $table) {
            $table->boolean('is_maaser')->default(false);
        });

        Schema::table('entries', function (Blueprint $table) {
            $table->unsignedInteger('maaser_rate')->nullable();
            $table->bigInteger('maaser_amount')->nullable();
            $table->bigInteger('maaser_deduction')->default(0);
            $table->string('maaser_deduction_reason')->nullable();
            $table->foreignId('maaser_for_id')->nullable()->constrained('entries')->cascadeOnDelete();
            $table->foreignId('covers_id')->nullable()->constrained('entries')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('entries', function (Blueprint $table) {
            $table->dropForeign(['maaser_for_id']);
            $table->dropForeign(['covers_id']);
            $table->dropColumn(['maaser_rate', 'maaser_amount', 'maaser_deduction', 'maaser_deduction_reason', 'maaser_for_id', 'covers_id']);
        });

        Schema::table('envelopes', function (Blueprint $table) {
            $table->dropColumn('is_maaser');
        });

        Schema::table('categories', function (Blueprint $table) {
            $table->dropColumn('maaser_rate');
        });
    }
};
