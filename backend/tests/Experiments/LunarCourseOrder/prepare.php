<?php

require __DIR__.'/bootstrap.php';
use Illuminate\Support\Facades\DB;
use Lunar\Models\Channel;
use Lunar\Models\Currency;

DB::statement('CREATE TABLE IF NOT EXISTS trial_enrollment_writes (id BIGINT AUTO_INCREMENT PRIMARY KEY, student BIGINT NOT NULL)');
foreach (['INSERT', 'UPDATE'] as $op) {
    DB::unprepared("CREATE TRIGGER IF NOT EXISTS trial_grant_$op AFTER $op ON course_enrollments FOR EACH ROW INSERT INTO trial_enrollment_writes(student) VALUES(NEW.user_id)");
}

Currency::firstOrCreate(['code' => 'EGP'], ['name' => 'Egyptian pound', 'decimal_places' => 2, 'exchange_rate' => 1, 'enabled' => true, 'default' => true]);
Channel::firstOrCreate(['handle' => 'course'], ['name' => 'Courses', 'default' => true]);
