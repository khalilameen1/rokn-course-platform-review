<?php

require __DIR__.'/bootstrap.php';
use Illuminate\Support\Facades\DB;

DB::statement('CREATE TABLE IF NOT EXISTS trial_enrollment_writes (id BIGINT AUTO_INCREMENT PRIMARY KEY, student BIGINT NOT NULL)');
foreach (['INSERT', 'UPDATE'] as $op) {
    DB::unprepared("CREATE TRIGGER IF NOT EXISTS trial_grant_$op AFTER $op ON course_enrollments FOR EACH ROW INSERT INTO trial_enrollment_writes(student) VALUES(NEW.user_id)");
}
