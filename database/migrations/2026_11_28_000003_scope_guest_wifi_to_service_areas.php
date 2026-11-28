<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_guest_wifi_settings', function (Blueprint $table): void {
            $table->dropUnique('business_guest_wifi_settings_business_id_unique');
            $table->string('scope', 24)->default('business')->after('business_id');
            $table->foreignId('section_id')->nullable()->after('scope')->constrained('sections')->nullOnDelete();
            $table->index(['business_id', 'section_id', 'scope']);
        });

        Schema::create('business_guest_wifi_sub_sections', function (Blueprint $table): void {
            $table->foreignId('guest_wifi_setting_id')->constrained('business_guest_wifi_settings')->cascadeOnDelete();
            $table->foreignId('sub_section_id')->constrained('sub_sections')->cascadeOnDelete();
            $table->timestamps();
            $table->primary(['guest_wifi_setting_id', 'sub_section_id'], 'guest_wifi_sub_sections_primary');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('business_guest_wifi_sub_sections');
        Schema::table('business_guest_wifi_settings', function (Blueprint $table): void {
            $table->dropIndex(['business_id', 'section_id', 'scope']);
            $table->dropConstrainedForeignId('section_id');
            $table->dropColumn('scope');
            $table->unique('business_id');
        });
    }
};
