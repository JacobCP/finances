<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A simple to-do list; an item may point at an investment, a loan or
        // a transaction, and loses the link (never the item) when that goes.
        Schema::create('todos', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->date('due_on')->nullable();
            $table->date('done_on')->nullable();
            $table->foreignId('investment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('loan_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('entry_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->index(['done_on', 'due_on']);
        });

        // The day's real rate, CAD per USD in millionths, as the Bank of
        // Canada publishes it. Only for combined views; never used to write
        // an entry.
        Schema::create('exchange_rates', function (Blueprint $table) {
            $table->id();
            $table->date('date')->unique();
            $table->bigInteger('rate');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
        Schema::dropIfExists('todos');
    }
};
