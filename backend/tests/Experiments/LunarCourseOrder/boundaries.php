<?php

require __DIR__.'/bootstrap.php';
use App\Models\Course;
use App\Models\Setting;
use App\Models\User;
use App\Services\CourseCheckoutService;
use App\Services\WalletService;
use Illuminate\Support\Facades\DB;

$fixture = DB::transaction(function () {
    $course = Course::whereHas('accessPlans', fn ($q) => $q->where('code', 'basic'))->firstOrFail();
    $u = User::forceCreate(['name_ar' => 'Boundary', 'email' => uniqid().'@example.test', 'role' => 'client', 'active' => true, 'gender' => 'other']);
    app(WalletService::class)->credit($u->id, 1000, 'welcome_bonus', 'initial-'.$u->id);
    $plan = $course->accessPlans()->where('code', 'basic')->sole();
    $s = Setting::firstOrNew();
    $cases = [];
    foreach ([['0.01', 99, 1, 1], ['0.99', 99, 1, 1], ['1.01', 99, 100, 101], ['9.99', 0, 10, 999], ['1.01', 99, 10, 11]] as [$price,$cap,$rate,$expected]) {
        $plan->update(['price_egp' => $price]);
        $s->forceFill(['reward_coin_piastres' => $rate, 'reward_discount_percent' => $cap])->save();
        $q = app(CourseCheckoutService::class)->create($u, ['course_id' => $course->id, 'access_plan_code' => 'basic', 'channel' => 'direct', 'funding_mode' => 'course_payment']);
        if ($expected !== $q['final_price'] || $q['final_price'] < 1) {
            throw new RuntimeException('bad boundary '.$price.' '.$q['final_price']);
        }
        $cases[] = $q['final_price'];
    }

    return $cases;
});
echo json_encode($fixture);
