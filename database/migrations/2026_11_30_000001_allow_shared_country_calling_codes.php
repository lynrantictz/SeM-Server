<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $indexes = Schema::getIndexes('countries');
        foreach ($indexes as $index) {
            if (($index['unique'] ?? false) && ($index['columns'] ?? []) === ['phone_code']) {
                Schema::table('countries', fn (Blueprint $table) => $table->dropUnique($index['name']));
                break;
            }
        }

        $indexes = Schema::getIndexes('countries');
        $hasPhoneCodeIndex = collect($indexes)->contains(fn (array $index) => ($index['columns'] ?? []) === ['phone_code']);
        if (! $hasPhoneCodeIndex) {
            Schema::table('countries', fn (Blueprint $table) => $table->index('phone_code'));
        }
    }

    public function down(): void
    {
        $hasDuplicateCodes = DB::table('countries')
            ->select('phone_code')
            ->groupBy('phone_code')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        $indexes = Schema::getIndexes('countries');
        foreach ($indexes as $index) {
            if (! ($index['unique'] ?? false) && ($index['columns'] ?? []) === ['phone_code']) {
                Schema::table('countries', fn (Blueprint $table) => $table->dropIndex($index['name']));
                break;
            }
        }

        if ($hasDuplicateCodes) {
            // Shared calling codes are valid data; keep a normal index instead
            // of deleting countries or failing a rollback to restore uniqueness.
            Schema::table('countries', fn (Blueprint $table) => $table->index('phone_code'));
            return;
        }

        Schema::table('countries', fn (Blueprint $table) => $table->unique('phone_code'));
    }
};
