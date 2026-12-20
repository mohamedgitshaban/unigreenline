<?php

namespace Modules\HR\Tests\Feature;

use Modules\HR\Models\Applicant;

/**
 * What the HR endpoints say when they refuse follows `Accept-Language`.
 */
class LocalizedMessagesTest extends HrTestCase
{
    public function test_says_an_applicant_has_no_cv_in_the_language_asked_for(): void
    {
        $this->actingAsRole('Administrator');
        $applicant = Applicant::factory()->recycle($this->tenant)->create(['resume_path' => null]);

        $this->getJson("/api/v1/applicants/{$applicant->id}/resume")
            ->assertNotFound()
            ->assertJsonPath('message', 'This applicant has no CV on file.');

        $this->withHeaders(['Accept-Language' => 'ar'])->getJson("/api/v1/applicants/{$applicant->id}/resume")
            ->assertNotFound()
            ->assertJsonPath('message', 'لا توجد سيرة ذاتية مسجّلة لهذا المتقدم.');
    }
}
