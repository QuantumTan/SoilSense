<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $readingColumns = array_values(array_filter(
            ['ec', 'ec_unit'],
            fn (string $column): bool => Schema::hasColumn('sensor_readings', $column)
        ));
        if ($readingColumns !== []) {
            Schema::table('sensor_readings', function (Blueprint $table) use ($readingColumns) {
                $table->dropColumn($readingColumns);
            });
        }

        $requirementColumns = array_values(array_filter(
            ['max_ec', 'ec_unit'],
            fn (string $column): bool => Schema::hasColumn('crop_requirements', $column)
        ));
        if ($requirementColumns !== []) {
            Schema::table('crop_requirements', function (Blueprint $table) use ($requirementColumns) {
                $table->dropColumn($requirementColumns);
            });
        }

        if (Schema::hasColumn('assessment_crop_evaluations', 'ec_status')) {
            Schema::table('assessment_crop_evaluations', function (Blueprint $table) {
                $table->dropColumn('ec_status');
            });
        }
    }

    public function down(): void
    {
        Schema::table('sensor_readings', function (Blueprint $table) {
            if (!Schema::hasColumn('sensor_readings', 'ec')) {
                $table->decimal('ec', 7, 2)->nullable()->after('temperature')->comment('Electrical conductivity');
            }
            if (!Schema::hasColumn('sensor_readings', 'ec_unit')) {
                $table->string('ec_unit', 20)->nullable()->default('mS/cm')->after('ec');
            }
        });

        Schema::table('crop_requirements', function (Blueprint $table) {
            if (!Schema::hasColumn('crop_requirements', 'max_ec')) {
                $table->decimal('max_ec', 7, 2)->nullable()->after('optimal_temperature_max');
            }
            if (!Schema::hasColumn('crop_requirements', 'ec_unit')) {
                $table->string('ec_unit', 20)->default('mS/cm')->after('max_ec');
            }
        });

        Schema::table('assessment_crop_evaluations', function (Blueprint $table) {
            if (!Schema::hasColumn('assessment_crop_evaluations', 'ec_status')) {
                $table->string('ec_status')->default('missing')->after('temperature_status');
            }
        });
    }
};
