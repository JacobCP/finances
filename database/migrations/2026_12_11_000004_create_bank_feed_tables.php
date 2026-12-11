<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Data in, part two (.specs/finances.md, build step 2): bank feeds,
     * transfers and reconciliation.
     *
     * - A bank connection is one Plaid item or one SimpleFIN access URL. Its
     *   credentials (Plaid's access token, SimpleFIN's access URL) are stored
     *   encrypted with the app key. `feed_accounts` is what the bank last
     *   said it holds, so each can be tied to one of Jacob's accounts.
     * - An account fed by a connection names the bank's account id, and takes
     *   no transaction dated before `feed_from`, so a feed never runs over
     *   an opening balance.
     * - A balance check is a balance the bank reported, or one Jacob entered,
     *   on a date. It is what the books are compared with; it is not a
     *   balance the app keeps, which are always summed from postings.
     * - A transfer is an entry of kind `transfer` holding its two bank
     *   transactions the way a combined line holds its originals, through
     *   `entries.combined_id`.
     */
    public function up(): void
    {
        Schema::create('bank_connections', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 10);
            $table->string('institution');
            $table->text('credentials');
            $table->string('item_id')->nullable()->unique();
            $table->text('cursor')->nullable();
            $table->json('feed_accounts')->nullable();
            $table->json('ignored')->nullable();
            $table->string('status')->default('connected');
            $table->text('last_error')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
        });

        Schema::table('accounts', function (Blueprint $table) {
            $table->foreignId('bank_connection_id')->nullable()->constrained()->nullOnDelete();
            $table->string('feed_account_id')->nullable();
            $table->date('feed_from')->nullable();
            $table->unique(['bank_connection_id', 'feed_account_id']);
        });

        Schema::create('balance_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->bigInteger('amount');
            $table->string('source', 10);
            $table->timestamps();
            $table->unique(['account_id', 'date', 'source']);
        });

        // Bank lines Jacob deleted, by their import key, so a feed or a file
        // that sends them again does not bring them back.
        Schema::create('kept_out_lines', function (Blueprint $table) {
            $table->id();
            $table->string('external_id')->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kept_out_lines');
        Schema::dropIfExists('balance_checks');

        Schema::table('accounts', function (Blueprint $table) {
            $table->dropUnique(['bank_connection_id', 'feed_account_id']);
            $table->dropConstrainedForeignId('bank_connection_id');
            $table->dropColumn(['feed_account_id', 'feed_from']);
        });

        Schema::dropIfExists('bank_connections');
    }
};
