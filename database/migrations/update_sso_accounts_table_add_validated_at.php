<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Named to sort after create_sso_accounts_table, as package migrations have no timestamp prefix.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sso_accounts', function (Blueprint $table) {
            $table->timestamp('validated_at')->nullable()->after('expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('sso_accounts', function (Blueprint $table) {
            $table->dropColumn('validated_at');
        });
    }
};
