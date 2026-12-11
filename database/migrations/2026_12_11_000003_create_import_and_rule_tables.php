<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Data in, part one (.specs/finances.md, build step 2): file imports,
     * rules, and combined lines.
     *
     * - A file import is a batch of entries from one CSV or OFX file. Each
     *   imported entry keeps an `external_id` (the bank's own id, or a hash
     *   for CSV), unique, so the same line never arrives twice.
     * - A combined line is an entry of kind `combined` that holds the
     *   envelope side; its originals keep their account side and point at it
     *   through `combined_id`.
     * - A rule places a new transaction by account, payee and direction.
     */
    public function up(): void
    {
        Schema::create('file_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('format', 8);
            $table->unsignedInteger('added')->default(0);
            $table->unsignedInteger('skipped')->default(0);
            $table->unsignedInteger('placed')->default(0);
            $table->timestamps();
        });

        Schema::table('entries', function (Blueprint $table) {
            $table->string('external_id')->nullable()->unique();
            $table->foreignId('file_import_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('combined_id')->nullable()->constrained('entries')->nullOnDelete();
        });

        Schema::table('accounts', function (Blueprint $table) {
            // How this bank's CSV is read, remembered after the first import.
            $table->json('csv_layout')->nullable();
        });

        Schema::create('rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('match');
            $table->string('direction', 3)->default('any');
            $table->foreignId('envelope_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->string('payee')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rules');

        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn('csv_layout');
        });

        Schema::table('entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('combined_id');
            $table->dropConstrainedForeignId('file_import_id');
            $table->dropUnique(['external_id']);
            $table->dropColumn('external_id');
        });

        Schema::dropIfExists('file_imports');
    }
};
