<?php

namespace Tests\Concerns;

use Illuminate\Support\Collection;
use Laravel\Sanctum\Sanctum;
use Modules\Core\Models\Tenant;
use Modules\Core\Models\User;

/**
 * Reads the ledger the way an administrator does, through the API, to check what a business flow posted.
 * The test must have seeded the roles (RolePermissionSeeder).
 */
trait ReadsJournal
{
    /**
     * The journal entries posted against a document (its `ref`), as the API returns them, newest first.
     *
     * @return Collection<int, array<string, mixed>>
     */
    protected function journalEntriesOf(Tenant $tenant, string $ref, string $locale = 'en'): Collection
    {
        $administrator = User::factory()->recycle($tenant)->create();
        $administrator->assignRole('Administrator');
        Sanctum::actingAs($administrator);

        $entries = $this->withHeaders(['Accept-Language' => $locale])->getJson('/api/v1/journal-entries?per_page=100')->assertOk()->json('data');

        return collect($entries)->where('ref', $ref)->values();
    }
}
