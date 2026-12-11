<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Investments and loans (.specs/finances.md, build step 5).
     *
     * An investment belongs to one envelope and counts as its Assets: the
     * sum of the Assets postings of the entries linked to it (capital in
     * and returned, its opening value and its valuations). A loan belongs
     * to one envelope and counts as its Loans the same way. Nothing here
     * stores a balance.
     *
     * entries.investment_role says what a linked transaction is to the
     * investment. entries.valuation is the value Jacob entered on a
     * revaluation; its posting is the change since the value before.
     * entries.loan_interest is the part of a loan payment that is interest
     * (cents, never negative), kept in Cash with its own category and out
     * of the loan's balance.
     *
     * A commitment is a promised future payment; it stops being promised
     * once a payment is tied to it (entry_id) or it is marked settled.
     */
    public function up(): void
    {
        Schema::create('investments', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->foreignId('envelope_id')->constrained()->restrictOnDelete();
            $table->string('currency', 3);
            $table->string('standing')->default('confirmed');
            $table->date('sold_on')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('investment_groups', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->timestamps();
        });

        Schema::create('investment_investment_group', function (Blueprint $table) {
            $table->foreignId('investment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('investment_group_id')->constrained()->cascadeOnDelete();
            $table->primary(['investment_id', 'investment_group_id']);
        });

        Schema::create('loans', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('direction');
            $table->string('currency', 3);
            $table->foreignId('envelope_id')->constrained()->restrictOnDelete();
            $table->foreignId('investment_id')->nullable()->constrained()->nullOnDelete();
            $table->string('standing')->default('confirmed');
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::table('entries', function (Blueprint $table) {
            $table->foreignId('investment_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('investment_role')->nullable();
            $table->bigInteger('valuation')->nullable();
            $table->foreignId('loan_id')->nullable()->constrained()->restrictOnDelete();
            $table->bigInteger('loan_interest')->default(0);
        });

        // Counts the times tying an account reset a connection's sync, so
        // a sync running meanwhile can tell, even from an already empty
        // cursor (part 5's review: the reset was lost).
        Schema::table('bank_connections', function (Blueprint $table) {
            $table->unsignedInteger('resets')->default(0);
        });

        Schema::create('commitments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('investment_id')->constrained()->cascadeOnDelete();
            $table->date('due_on')->nullable();
            $table->bigInteger('amount');
            $table->string('description')->nullable();
            $table->foreignId('entry_id')->nullable()->constrained()->nullOnDelete();
            $table->date('settled_on')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commitments');

        Schema::table('bank_connections', function (Blueprint $table) {
            $table->dropColumn('resets');
        });

        Schema::table('entries', function (Blueprint $table) {
            $table->dropForeign(['investment_id']);
            $table->dropForeign(['loan_id']);
            $table->dropColumn(['investment_id', 'investment_role', 'valuation', 'loan_id', 'loan_interest']);
        });

        Schema::dropIfExists('loans');
        Schema::dropIfExists('investment_investment_group');
        Schema::dropIfExists('investment_groups');
        Schema::dropIfExists('investments');
    }
};
