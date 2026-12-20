<?php

namespace Modules\Core\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The `Accept-Language` header picks the language of every human-readable string in an API response.
 */
class SetLocaleTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The test client sends `Accept-Language: en-us,en;q=0.5` unless told otherwise, so an empty value stands for "no header".
     *
     * @return array<string, array{0: array<string, string>, 1: string}>
     */
    public static function acceptLanguageHeaders(): array
    {
        return [
            'no header' => [['Accept-Language' => ''], 'en'],
            'english' => [['Accept-Language' => 'en'], 'en'],
            'arabic' => [['Accept-Language' => 'ar'], 'ar'],
            'a regional tag of a supported language' => [['Accept-Language' => 'ar-EG'], 'ar'],
            'the higher quality value wins' => [['Accept-Language' => 'en;q=0.4, ar;q=0.9'], 'ar'],
            'the first supported language of a list' => [['Accept-Language' => 'fr, ar;q=0.8, en;q=0.7'], 'ar'],
            'a language the API does not speak' => [['Accept-Language' => 'fr'], 'en'],
            'a wildcard' => [['Accept-Language' => '*'], 'en'],
        ];
    }

    /**
     * @param  array<string, string>  $headers
     */
    #[DataProvider('acceptLanguageHeaders')]
    public function test_answers_in_the_best_supported_language(array $headers, string $expectedLocale): void
    {
        $this->withHeaders($headers)
            ->getJson('/api/health')
            ->assertOk()
            ->assertHeader('Content-Language', $expectedLocale)
            ->assertHeader('Vary', 'Accept-Language');
    }

    public function test_falls_back_to_the_application_locale_when_the_default_is_not_english(): void
    {
        config(['app.locale' => 'ar']);

        $this->withHeaders(['Accept-Language' => ''])->getJson('/api/health')->assertHeader('Content-Language', 'ar');
        $this->withHeaders(['Accept-Language' => 'en'])->getJson('/api/health')->assertHeader('Content-Language', 'en');
        $this->withHeaders(['Accept-Language' => 'fr'])->getJson('/api/health')->assertHeader('Content-Language', 'ar');
    }

    public function test_returns_422_with_the_validation_message_in_arabic(): void
    {
        $this->withHeaders(['Accept-Language' => 'ar'])
            ->postJson('/api/v1/auth/login', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email' => 'الحقل البريد الإلكتروني مطلوب.', 'password' => 'الحقل كلمة المرور مطلوب.'])
            ->assertJsonPath('message', 'الحقل البريد الإلكتروني مطلوب. (وخطأ آخر)');
    }

    public function test_returns_422_with_the_validation_message_in_english_without_a_header(): void
    {
        $this->withHeaders(['Accept-Language' => ''])
            ->postJson('/api/v1/auth/login', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email' => 'The email field is required.', 'password' => 'The password field is required.'])
            ->assertJsonPath('message', 'The email field is required. (and 1 more error)');
    }

    public function test_returns_401_with_the_message_in_the_language_asked_for(): void
    {
        $this->getJson('/api/v1/auth/me')
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthenticated.']);

        $this->withHeaders(['Accept-Language' => 'ar'])
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'لم يتم تسجيل الدخول.']);
    }
}
