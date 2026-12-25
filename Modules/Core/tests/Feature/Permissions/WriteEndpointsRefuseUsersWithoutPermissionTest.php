<?php

namespace Modules\Core\Tests\Feature\Permissions;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Models\User;
use Tests\TestCase;

/**
 * {@see EveryEndpointIsGuardedTest} checks that every endpoint names its permission; this one checks that the
 * permission is enforced. A signed-in user whose role holds no permission at all is refused with 403 by every endpoint
 * that creates, changes or deletes something, before the request is even validated — so approving a write-off, posting
 * a journal entry or receiving stock needs its own right, not just a login.
 */
class WriteEndpointsRefuseUsersWithoutPermissionTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Write endpoints open to any signed-in user on purpose: authentication itself, a user's own inbox and saving
     * one's own abandoned form.
     *
     * @var array<int, string>
     */
    private const OPEN_TO_ANY_SIGNED_IN_USER = [
        'POST api/v1/auth/login', 'POST api/v1/auth/logout', 'POST api/v1/auth/change-password',
        'PUT api/v1/notifications/read-all', 'PUT api/v1/notifications/{id}/read',
        'POST api/v1/discarded-actions',
    ];

    public function test_every_write_endpoint_refuses_a_user_whose_role_holds_no_permission(): void
    {
        // The id in a path is only a placeholder here: the refusal must come before anything is looked up. Hundreds of
        // requests in a row would hit the rate limit, which is not what is being checked.
        $this->withoutMiddleware([SubstituteBindings::class, ThrottleRequests::class]);
        Sanctum::actingAs(User::factory()->create());

        $notRefused = [];
        $checked = 0;

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/')) {
                continue;
            }

            $method = collect($route->methods())->first(fn (string $method) => in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true));

            if ($method === null || in_array("{$method} {$route->uri()}", self::OPEN_TO_ANY_SIGNED_IN_USER, true)) {
                continue;
            }

            $path = '/'.preg_replace('/\{[^}]+\}/', 'placeholder', $route->uri());
            $status = $this->json($method, $path, [])->getStatusCode();
            $checked++;

            if ($status !== 403) {
                $notRefused[] = "{$method} {$route->uri()} answered {$status}";
            }
        }

        $this->assertGreaterThan(100, $checked, 'The route list looks too short to be the whole API.');
        $this->assertSame([], $notRefused, "These write endpoints did not answer 403 to a user without permissions:\n".implode("\n", $notRefused));
    }
}
