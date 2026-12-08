<?php

use App\Models\BookingSetting;
use Illuminate\Database\Migrations\Migration;
use Spatie\Activitylog\Models\Activity;

/**
 * Settings saves used to write gateway keys into the activity log in plain text (AUDIT #26).
 * New entries are masked by BookingSetting::tapActivity(); this masks the old ones.
 */
return new class extends Migration
{
    public function up(): void
    {
        Activity::where('subject_type', BookingSetting::class)->each(function (Activity $activity) {
            $properties = $activity->properties->toArray();
            $key = $properties['attributes']['key'] ?? $properties['old']['key'] ?? BookingSetting::find($activity->subject_id)?->key;

            if (! $key || ! BookingSetting::isSecretKey($key)) {
                return;
            }

            foreach (['attributes', 'old'] as $side) {
                if (filled($properties[$side]['value'] ?? null)) {
                    $properties[$side]['value'] = '********';
                }
            }

            $activity->properties = collect($properties);
            $activity->save();
        });
    }

    public function down(): void
    {
        // Masked values cannot be restored.
    }
};
