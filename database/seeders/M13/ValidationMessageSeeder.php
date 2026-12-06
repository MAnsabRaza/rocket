<?php

namespace Database\Seeders\M13;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use RuntimeException;

/** M13.2: verify 27 flinkiso.validation.* keys + flagged VR-028 calculated_value. Idempotent + transactional. */
class ValidationMessageSeeder extends Seeder
{
    public const VALIDATION_KEYS = [
        // 21 active
        'required','max_length','numeric_range','date_valid','valid_lookup','integer','decimal_precision','email',
        'key_format','attachment','dependency','conditional_required','date_not_future','score_range','iso_date',
        'role_scoped_user','date_order','unique_in_scope','json_schema','valid_relation','different_user',
        // 6 reserved/retired
        'min_max','percentage','currency','phone','url','max_length_255',
        // flagged addition not in frozen M11 manifest
        'calculated_value',
    ];

    public const VALIDATION_COUNT = 28;

    public function run(): void
    {
        DB::transaction(function (): void {
            $loaded = [];
            foreach (self::VALIDATION_KEYS as $key) {
                $translationKey = 'flinkiso.validation.' . $key;
                if (!Lang::has($translationKey)) throw new RuntimeException("M13.2 missing key: {$translationKey}");
                $value = Lang::get($translationKey);
                if (!is_string($value) || trim($value) === '') throw new RuntimeException("M13.2 empty message: {$translationKey}");
                $loaded[$key] = $value;
            }
            if (count($loaded) !== self::VALIDATION_COUNT) {
                throw new RuntimeException(sprintf('M13.2 expected %d validation messages, loaded %d.', self::VALIDATION_COUNT, count($loaded)));
            }
            $message = sprintf('M13.2 validation messages loaded: %d', count($loaded));
            if ($this->command) $this->command->info($message); else logger()->info($message);
        });
    }
}
