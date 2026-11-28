<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Add user ownership to iot_devices and enforce unique non-null api_token_hash
        if (!Schema::hasColumn('iot_devices', 'user_id')) {
            Schema::table('iot_devices', function (Blueprint $table) {
                $table->foreignId('user_id')->nullable()->after('id')->constrained('users')->nullOnDelete();
            });
        }

        $duplicateHashes = DB::table('iot_devices')
            ->select('api_token_hash')
            ->whereNotNull('api_token_hash')
            ->groupBy('api_token_hash')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('api_token_hash');

        foreach ($duplicateHashes as $hash) {
            $keepId = DB::table('iot_devices')
                ->where('api_token_hash', $hash)
                ->min('id');

            DB::table('iot_devices')
                ->where('api_token_hash', $hash)
                ->where('id', '!=', $keepId)
                ->update(['api_token_hash' => null]);
        }

        Schema::table('iot_devices', function (Blueprint $table) {
            if (!Schema::hasIndex('iot_devices', 'iot_devices_user_id_index')) {
                $table->index('user_id', 'iot_devices_user_id_index');
            }
            if (!Schema::hasIndex('iot_devices', 'iot_devices_api_token_hash_unique')) {
                $table->unique('api_token_hash', 'iot_devices_api_token_hash_unique');
            }
        });

        // 2. Sensor readings query and idempotency indexes
        Schema::table('sensor_readings', function (Blueprint $table) {
            if (!Schema::hasIndex('sensor_readings', 'sensor_readings_recorded_at_index')) {
                $table->index('recorded_at', 'sensor_readings_recorded_at_index');
            }
            if (!Schema::hasIndex('sensor_readings', 'sensor_readings_dev_sample_created_idx')) {
                $table->index(['device_id', 'soil_sample_id', 'created_at'], 'sensor_readings_dev_sample_created_idx');
            }
        });

        // 3. Assessment crop evaluations deduplication + unique/lookup indexes
        $duplicateEvaluations = DB::table('assessment_crop_evaluations')
            ->select('soil_assessment_id', 'crop_profile_id', DB::raw('MAX(id) as keep_id'))
            ->groupBy('soil_assessment_id', 'crop_profile_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($duplicateEvaluations as $dup) {
            DB::table('assessment_crop_evaluations')
                ->where('soil_assessment_id', $dup->soil_assessment_id)
                ->where('crop_profile_id', $dup->crop_profile_id)
                ->where('id', '!=', $dup->keep_id)
                ->delete();
        }

        Schema::table('assessment_crop_evaluations', function (Blueprint $table) {
            if (!Schema::hasIndex('assessment_crop_evaluations', 'ace_assessment_crop_unique')) {
                $table->unique(['soil_assessment_id', 'crop_profile_id'], 'ace_assessment_crop_unique');
            }
            if (!Schema::hasIndex('assessment_crop_evaluations', 'ace_crop_profile_idx')) {
                $table->index('crop_profile_id', 'ace_crop_profile_idx');
            }
        });

        // 4. Soil samples indexes + remove hardcoded operator default
        Schema::table('soil_samples', function (Blueprint $table) {
            if (!Schema::hasIndex('soil_samples', 'soil_samples_device_id_index')) {
                $table->index('device_id', 'soil_samples_device_id_index');
            }
            if (!Schema::hasIndex('soil_samples', 'soil_samples_user_id_index')) {
                $table->index('user_id', 'soil_samples_user_id_index');
            }
            if (!Schema::hasIndex('soil_samples', 'soil_samples_status_collected_idx')) {
                $table->index(['assessment_status', 'collected_at'], 'soil_samples_status_collected_idx');
            }
            $table->string('operator_name')->nullable()->default(null)->change();
        });

        // 5. Crop recommendations & crop requirements integrity indexes
        Schema::table('crop_recommendations', function (Blueprint $table) {
            if (!Schema::hasIndex('crop_recommendations', 'crop_recommendations_soil_assessment_id_index')) {
                $table->index('soil_assessment_id', 'crop_recommendations_soil_assessment_id_index');
            }
        });

        $duplicateReqs = DB::table('crop_requirements')
            ->select('crop_profile_id', DB::raw('MAX(id) as keep_id'))
            ->groupBy('crop_profile_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($duplicateReqs as $dup) {
            DB::table('crop_requirements')
                ->where('crop_profile_id', $dup->crop_profile_id)
                ->where('id', '!=', $dup->keep_id)
                ->delete();
        }

        Schema::table('crop_requirements', function (Blueprint $table) {
            if (!Schema::hasIndex('crop_requirements', 'crop_requirements_crop_profile_id_unique')) {
                $table->unique('crop_profile_id', 'crop_requirements_crop_profile_id_unique');
            }
        });

        // 6. Fertilizer recommendations fallback_reason column
        if (!Schema::hasColumn('fertilizer_recommendations', 'fallback_reason')) {
            Schema::table('fertilizer_recommendations', function (Blueprint $table) {
                $table->text('fallback_reason')->nullable()->after('fallback_used');
            });
        }

        // 7. Users region nullable with NULL default
        Schema::table('users', function (Blueprint $table) {
            $table->string('region')->nullable()->default(null)->change();
        });
    }

    public function down(): void
    {
        DB::table('users')->whereNull('region')->update(['region' => 'CALABARZON']);
        Schema::table('users', function (Blueprint $table) {
            $table->string('region')->nullable(false)->default('CALABARZON')->change();
        });

        if (Schema::hasColumn('fertilizer_recommendations', 'fallback_reason')) {
            Schema::table('fertilizer_recommendations', function (Blueprint $table) {
                $table->dropColumn('fallback_reason');
            });
        }

        Schema::table('crop_requirements', function (Blueprint $table) {
            if (Schema::hasIndex('crop_requirements', 'crop_requirements_crop_profile_id_unique')) {
                $table->dropUnique('crop_requirements_crop_profile_id_unique');
            }
        });

        Schema::table('crop_recommendations', function (Blueprint $table) {
            if (Schema::hasIndex('crop_recommendations', 'crop_recommendations_soil_assessment_id_index')) {
                $table->dropIndex('crop_recommendations_soil_assessment_id_index');
            }
        });

        Schema::table('soil_samples', function (Blueprint $table) {
            $table->string('operator_name')->nullable()->default('Juan Dela Cruz')->change();
            if (Schema::hasIndex('soil_samples', 'soil_samples_status_collected_idx')) {
                $table->dropIndex('soil_samples_status_collected_idx');
            }
            if (Schema::hasIndex('soil_samples', 'soil_samples_user_id_index')) {
                $table->dropIndex('soil_samples_user_id_index');
            }
            if (Schema::hasIndex('soil_samples', 'soil_samples_device_id_index')) {
                $table->dropIndex('soil_samples_device_id_index');
            }
        });

        Schema::table('assessment_crop_evaluations', function (Blueprint $table) {
            if (Schema::hasIndex('assessment_crop_evaluations', 'ace_crop_profile_idx')) {
                $table->dropIndex('ace_crop_profile_idx');
            }
            if (Schema::hasIndex('assessment_crop_evaluations', 'ace_assessment_crop_unique')) {
                $table->dropUnique('ace_assessment_crop_unique');
            }
        });

        Schema::table('sensor_readings', function (Blueprint $table) {
            if (Schema::hasIndex('sensor_readings', 'sensor_readings_dev_sample_created_idx')) {
                $table->dropIndex('sensor_readings_dev_sample_created_idx');
            }
            if (Schema::hasIndex('sensor_readings', 'sensor_readings_recorded_at_index')) {
                $table->dropIndex('sensor_readings_recorded_at_index');
            }
        });

        Schema::table('iot_devices', function (Blueprint $table) {
            if (Schema::hasIndex('iot_devices', 'iot_devices_api_token_hash_unique')) {
                $table->dropUnique('iot_devices_api_token_hash_unique');
            }
            if (Schema::hasIndex('iot_devices', 'iot_devices_user_id_index')) {
                $table->dropIndex('iot_devices_user_id_index');
            }
            if (Schema::hasColumn('iot_devices', 'user_id')) {
                $table->dropConstrainedForeignId('user_id');
            }
        });
    }
};
