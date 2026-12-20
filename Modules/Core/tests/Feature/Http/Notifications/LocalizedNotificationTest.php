<?php

namespace Modules\Core\Tests\Feature\Http\Notifications;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Models\Notification;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;
use Tests\TestCase;

/**
 * A notification is made in one request and read in another, so its words are chosen when it is read:
 * the key and the values are stored, with the English text kept beside them.
 */
class LocalizedNotificationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->user = User::factory()->recycle($this->tenant)->create();
        Sanctum::actingAs($this->user);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function announceUpdate(array $params = []): Notification
    {
        return Notification::announce([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->user->id,
            'type' => 'customer.update',
            'unread' => true,
        ], 'core.notifications.change', $params + [
            'actor' => 'Mona',
            'verb' => ['term' => 'core.change_verbs.updated', 'default' => 'updated'],
            'verb_noun' => ['term' => 'core.change_verb_nouns.updated', 'default' => 'updated'],
            'label' => ['term' => 'core.entities.customer', 'default' => 'customer'],
            'named' => ['term' => 'core.notifications.change.named', 'params' => ['name' => 'Nile Farm']],
            'changed' => ['term' => 'core.notifications.change.changed', 'params' => ['fields' => ['list' => [['attribute' => 'name'], ['attribute' => 'phone']]]]],
        ]);
    }

    private function listedIn(string $language): TestResponse
    {
        return $this->withHeaders(['Accept-Language' => $language])->getJson('/api/v1/notifications')->assertOk();
    }

    public function test_keeps_the_english_text_with_the_key_and_values_to_word_it_again(): void
    {
        $note = $this->announceUpdate()->fresh();

        $this->assertSame('Customer updated', $note->title);
        $this->assertSame('Mona updated customer "Nile Farm". Changed: name, phone.', $note->body);
        $this->assertSame('core.notifications.change', $note->translation_key);
        $this->assertSame('Nile Farm', $note->translation_params['named']['params']['name']);
    }

    public function test_is_stored_in_english_even_when_it_is_made_while_the_app_speaks_arabic(): void
    {
        app()->setLocale('ar');

        try {
            $note = $this->announceUpdate();
        } finally {
            app()->setLocale('en');
        }

        $this->assertSame('Customer updated', $note->title);
    }

    public function test_is_listed_in_the_language_of_whoever_reads_it(): void
    {
        $note = $this->announceUpdate();

        $this->listedIn('ar')
            ->assertJsonPath('data.0.id', $note->id)
            ->assertJsonPath('data.0.title', 'تحديث العميل')
            ->assertJsonPath('data.0.body', 'Mona حدّث العميل "Nile Farm". تم تغيير: الاسم، رقم الهاتف.');

        $this->listedIn('en')
            ->assertJsonPath('data.0.title', 'Customer updated')
            ->assertJsonPath('data.0.body', 'Mona updated customer "Nile Farm". Changed: name, phone.');
    }

    public function test_is_shown_in_the_language_of_whoever_reads_it(): void
    {
        $note = $this->announceUpdate();

        $this->withHeaders(['Accept-Language' => 'ar'])
            ->getJson("/api/v1/notifications/{$note->id}")
            ->assertOk()
            ->assertJsonPath('data.title', 'تحديث العميل');
    }

    public function test_a_missing_actor_reads_as_someone_in_the_language_of_the_reader(): void
    {
        $this->announceUpdate(['actor' => ['term' => 'core.someone']]);

        $this->listedIn('ar')->assertJsonPath('data.0.body', 'شخص ما حدّث العميل "Nile Farm". تم تغيير: الاسم، رقم الهاتف.');
        $this->listedIn('en')->assertJsonPath('data.0.body', 'Someone updated customer "Nile Farm". Changed: name, phone.');
    }

    public function test_a_word_without_a_translation_falls_back_to_its_default(): void
    {
        $this->announceUpdate(['label' => ['term' => 'core.entities.gadget', 'default' => 'gadget']]);

        $this->listedIn('ar')->assertJsonPath('data.0.body', 'Mona حدّث gadget "Nile Farm". تم تغيير: الاسم، رقم الهاتف.');
    }

    public function test_a_notification_made_before_keys_existed_keeps_its_stored_text_in_every_language(): void
    {
        Notification::factory()->recycle($this->tenant)->create(['user_id' => $this->user->id, 'title' => 'Old title', 'body' => 'Old body']);

        foreach (['ar', 'en'] as $language) {
            $this->listedIn($language)
                ->assertJsonPath('data.0.title', 'Old title')
                ->assertJsonPath('data.0.body', 'Old body');
        }
    }
}
