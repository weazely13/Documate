<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Signers get an email each time their signature is placed on a document; on by default, switchable in Account settings. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'signature_email_alerts')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('signature_email_alerts')->default(true);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'signature_email_alerts')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('signature_email_alerts');
            });
        }
    }
};
