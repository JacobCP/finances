<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Envelope moves (.specs/finances.md, build step 3). A move is an entry
     * of kind `move` with two envelope postings in one currency. A virtual
     * currency exchange is an entry of kind `exchange` with four: the
     * envelope gives up one currency and takes the other, and the envelope
     * on the other side does the reverse, so each currency still sums to
     * what the accounts hold. `rate` is the rate it was made at, in Canadian
     * dollars per US dollar; only an exchange has one.
     */
    public function up(): void
    {
        Schema::table('entries', function (Blueprint $table) {
            $table->decimal('rate', 12, 6)->nullable()->after('notes');
        });
    }

    public function down(): void
    {
        Schema::table('entries', function (Blueprint $table) {
            $table->dropColumn('rate');
        });
    }
};
