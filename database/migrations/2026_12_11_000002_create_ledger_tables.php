<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Accounts, envelopes and the entries between them (.specs/finances.md,
     * build step 1).
     *
     * An entry has two sides: postings on real accounts and postings on
     * envelopes. Balances are always summed from postings, never stored.
     * Amounts are whole cents, negative for money out.
     */
    public function up(): void
    {
        Schema::create('entities', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('kind');
            $table->timestamps();
        });

        Schema::create('envelopes', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('standing')->default('confirmed');
            $table->timestamps();
        });

        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entity_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->string('kind');
            $table->string('currency', 3);
            $table->foreignId('usual_envelope_id')->nullable()->constrained('envelopes')->nullOnDelete();
            $table->string('standing')->default('confirmed');
            $table->timestamps();
        });

        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('categories')->restrictOnDelete();
            $table->string('name');
            $table->string('kind');
            $table->timestamps();
            $table->unique(['parent_id', 'name']);
        });

        Schema::create('tags', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->timestamps();
        });

        Schema::create('entries', function (Blueprint $table) {
            $table->id();
            $table->string('kind')->index();
            $table->date('date')->index();
            $table->string('payee')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('postings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entry_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('envelope_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('bucket')->default('cash');
            $table->string('currency', 3);
            $table->bigInteger('amount');
            $table->foreignId('category_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('description')->nullable();
            $table->timestamps();
            $table->index(['envelope_id', 'currency', 'bucket']);
        });

        Schema::create('posting_tag', function (Blueprint $table) {
            $table->foreignId('posting_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained()->cascadeOnDelete();
            $table->primary(['posting_id', 'tag_id']);
        });

        Schema::create('attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entry_id')->constrained()->cascadeOnDelete();
            $table->string('disk');
            $table->string('path');
            $table->string('name');
            $table->string('mime')->nullable();
            $table->unsignedBigInteger('size');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attachments');
        Schema::dropIfExists('posting_tag');
        Schema::dropIfExists('postings');
        Schema::dropIfExists('entries');
        Schema::dropIfExists('tags');
        Schema::dropIfExists('categories');
        Schema::dropIfExists('accounts');
        Schema::dropIfExists('envelopes');
        Schema::dropIfExists('entities');
    }
};
