<?php

namespace Tests\Feature;

use App\Authorization\PermissionDecision;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class PermissionDecisionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/test/permission/allowed', function (PermissionDecision $decision) {
            $decision->authorize('returns.approve', true, ['orders.view', 'returns.approve'], []);

            return response()->noContent();
        });

        Route::get('/test/permission/denied', function (PermissionDecision $decision) {
            $decision->authorize('returns.approve', true, ['returns.approve'], ['returns.approve']);
        });

        Route::get('/test/permission/missing', function (PermissionDecision $decision) {
            $decision->authorize('returns.approve', true, ['orders.view'], []);
        });

        Route::get('/test/permission/other-company', function (PermissionDecision $decision) {
            $decision->authorize('returns.approve', false, ['returns.approve'], []);
        });
    }

    public function test_permissions_from_active_profiles_can_grant_access(): void
    {
        $this->get('/test/permission/allowed')->assertNoContent();
    }

    public function test_explicit_denial_takes_priority_and_explains_the_next_step(): void
    {
        $this->get('/test/permission/denied')
            ->assertForbidden()
            ->assertSee('<dialog', false)
            ->assertSee('açıkça yasaklıyor')
            ->assertSee('yöneticinize bildirin');
    }

    public function test_missing_permission_has_a_distinct_response(): void
    {
        $this->getJson('/test/permission/missing')
            ->assertForbidden()
            ->assertJsonPath('code', 'permission_missing');
    }

    public function test_access_to_another_company_is_hidden_even_with_a_grant(): void
    {
        $this->getJson('/test/permission/other-company')
            ->assertNotFound()
            ->assertJsonMissingPath('code');
    }
}
