<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The starter's Message example, gone with part 1. A database that ran its
     * old migration still has the table; this takes it away.
     */
    public function up(): void
    {
        Schema::dropIfExists('messages');
    }

    public function down(): void
    {
        //
    }
};
