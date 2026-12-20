<?php

namespace Modules\Manufacturing\Tests\Feature\Http;

use Laravel\Sanctum\Sanctum;
use Modules\Core\Models\Notification;
use Modules\Core\Models\User;
use Modules\Manufacturing\Events\MrpPlanningCompleted;
use Modules\Manufacturing\Events\QualityCheckFailed;
use Modules\Manufacturing\Listeners\CreateManufacturingNotifications;
use Modules\Manufacturing\Tests\ManufacturingTestCase;

/**
 * What the manufacturing endpoints say, and what their notifications tell, follows the language of whoever reads it.
 */
class LocalizedMessagesTest extends ManufacturingTestCase
{
    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = User::factory()->recycle($this->tenant)->create();
        $this->manager->assignRole('Administrator');
        Sanctum::actingAs($this->manager);
    }

    public function test_says_there_is_no_planning_run_yet_in_the_language_asked_for(): void
    {
        $this->getJson('/api/v1/mrp/shortages')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'There is no finished planning run yet. Run planning first.');

        $this->withHeaders(['Accept-Language' => 'ar'])->getJson('/api/v1/mrp/shortages')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'لا يوجد تشغيل تخطيط منتهٍ بعد. شغّل التخطيط أولاً.');
    }

    public function test_a_finished_planning_run_is_announced_in_the_language_of_the_reader(): void
    {
        (new CreateManufacturingNotifications)->handle(new MrpPlanningCompleted($this->tenant->id, null, ['number' => 'MRP-7', 'stats' => ['manufacture' => 2, 'purchase' => 3]]));

        $this->assertSame('Planning run MRP-7 finished', Notification::query()->where('user_id', $this->manager->id)->sole()->title);

        $this->withHeaders(['Accept-Language' => 'ar'])->getJson('/api/v1/notifications')
            ->assertOk()
            ->assertJsonPath('data.0.title', 'انتهى تشغيل التخطيط MRP-7')
            ->assertJsonPath('data.0.body', 'تم اقتراح 2 اقتراح تصنيع و3 اقتراح شراء.');

        $this->withHeaders(['Accept-Language' => 'en'])->getJson('/api/v1/notifications')
            ->assertJsonPath('data.0.body', '2 manufacture and 3 purchase suggestion(s) proposed.');
    }

    public function test_a_failed_check_names_the_check_as_the_company_wrote_it_and_the_rest_in_the_language_of_the_reader(): void
    {
        (new CreateManufacturingNotifications)->handle(new QualityCheckFailed($this->tenant->id, null, ['name' => 'Weight check']));
        (new CreateManufacturingNotifications)->handle(new QualityCheckFailed($this->tenant->id));

        $bodies = fn (string $language) => collect($this->withHeaders(['Accept-Language' => $language])->getJson('/api/v1/notifications')->assertOk()->json('data'))->pluck('body')->sort()->values()->all();

        $this->assertSame(['A check failed and needs attention.', 'Weight check failed and needs attention.'], $bodies('en'));
        $this->assertSame(['فشل Weight check ويحتاج إلى متابعة.', 'فشل فحص ويحتاج إلى متابعة.'], $bodies('ar'));
    }
}
