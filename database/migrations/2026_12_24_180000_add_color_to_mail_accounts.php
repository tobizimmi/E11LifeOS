<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The palette at the time of this migration (MailAccount::COLORS). */
    private const COLORS = ['#4f46e5', '#0ea5e9', '#10b981', '#f59e0b', '#ef4444', '#a855f7', '#ec4899', '#64748b'];

    public function up(): void
    {
        Schema::table('mail_accounts', function (Blueprint $table) {
            $table->string('color', 7)->nullable()->after('label');
        });

        // Existing accounts get different colours, so the shared inbox is readable at once.
        DB::table('mail_accounts')->orderBy('label')->get(['id', 'user_id'])->groupBy('user_id')->each(function ($accounts): void {
            foreach ($accounts->values() as $index => $account) {
                DB::table('mail_accounts')->where('id', $account->id)->update(['color' => self::COLORS[$index % count(self::COLORS)]]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('mail_accounts', function (Blueprint $table) {
            $table->dropColumn('color');
        });
    }
};
