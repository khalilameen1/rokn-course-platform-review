<?php

require __DIR__.'/bootstrap.php';

use App\Models\Course;
use App\Models\CourseModule;
use App\Models\CourseSection;
use App\Models\Lesson;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Services\CourseCheckoutService;
use App\Services\CoursePlanAuthoringService;
use App\Services\KashierService;
use App\Services\WalletService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$out = DB::transaction(function () {
    $uid = (string) Str::uuid();
    $u = User::forceCreate(['name_ar' => 'Trial learner', 'email' => $uid.'@example.test', 'role' => 'client', 'active' => true, 'gender' => 'other']);
    $c = Course::forceCreate(['name_ar' => 'Trial course', 'name_en' => 'Trial course', 'description_ar' => 'Test', 'course_type' => 'online', 'price' => 300, 'is_main_course' => true, 'is_catalog_visible' => true, 'is_coming_soon' => false]);
    $module = CourseModule::create(['course_id' => $c->id, 'title_ar' => 'Module', 'order' => 1]);
    $lesson = Lesson::create(['list_id' => $c->id, 'title_ar' => 'Lesson', 'duration_minutes' => 1]);
    CourseSection::create(['course_id' => $c->id, 'module_id' => $module->id, 'title_ar' => 'Reel', 'section_type' => 'lesson', 'sectionable_type' => Lesson::class, 'sectionable_id' => $lesson->id, 'order' => 1]);
    app(CoursePlanAuthoringService::class)->createDefaults($c);
    $plan = $c->accessPlans()->where('code', 'basic')->sole();
    $plan->update(['price_egp' => '300.00']);
    $setting = Setting::firstOrNew();
    $setting->forceFill(['reward_coin_piastres' => 10, 'reward_discount_percent' => 20])->save();
    app(WalletService::class)->credit($u->id, 800, 'welcome_bonus', 'trial-welcome-'.$uid);
    $checkout = app(CourseCheckoutService::class);
    $q = $checkout->create($u, ['course_id' => $c->id, 'access_plan_code' => 'basic', 'channel' => 'direct', 'funding_mode' => 'course_payment']);
    checkTrial($q['original_price'] === 30000 && $q['final_price'] === 24000, 'incorrect course quote');
    $attempt = $checkout->authorize($u, $q['id']);
    checkTrial($attempt['payment']['can_resume'] && $attempt['payment']['checkout_url'] && ! $attempt['purchase'], 'incorrect payment authorization');
    checkTrial($attempt === $checkout->authorize($u, $q['id']), 'authorization replay changed');
    $o = Order::where('user_id', $u->id)->sole();
    $ref = $o->order_ref;
    $url = app(KashierService::class)->getHppUrl($ref, (string) $o->fresh()->final_amount, 'EGP', 'http://127.0.0.1/return');
    parse_str(parse_url($url, PHP_URL_QUERY), $params);
    checkTrial($params['orderId'] === $ref && $params['amount'] === '240.00', 'incorrect hosted payment terms');

    return ['order_id' => $o->id, 'reference' => $ref, 'course_id' => $c->id, 'plan_id' => $plan->id, 'user_id' => $u->id, 'quoted' => $q, 'gateway_amount' => $params['amount']];
});
echo json_encode($out,JSON_THROW_ON_ERROR);
