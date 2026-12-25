<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cash in investment accounts (.specs/finances.md): whether a connection
     * may read investment transactions, and when it last did. They have no
     * cursor, so the time is where the next read starts; empty means from
     * each account's "Take from" day.
     */
    public function up(): void
    {
        Schema::table('bank_connections', function (Blueprint $table) {
            $table->string('investments', 12)->nullable();
            $table->timestamp('investments_synced_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('bank_connections', function (Blueprint $table) {
            $table->dropColumn(['investments', 'investments_synced_at']);
        });
    }
};
