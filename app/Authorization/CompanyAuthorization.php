<?php

namespace App\Authorization;

use App\Exceptions\PermissionDenied;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class CompanyAuthorization
{
    public function __construct(private readonly PermissionDecision $decision) {}

    public function authorizeManager(int $companyId, int $actor): bool
    {
        $membership = DB::table('company_memberships')->where('company_id', $companyId)
            ->where('user_id', $actor)->where('active', true)->first(['is_owner']);
        abort_if($membership === null, 404);
        $owner = (bool) $membership->is_owner;
        $admin = DB::table('company_profile_assignments as assignment')
            ->join('permission_profiles as profile', 'profile.id', '=', 'assignment.profile_id')
            ->where('assignment.company_id', $companyId)->where('assignment.user_id', $actor)
            ->where('profile.role', 'admin')->exists();

        if (! $owner && ! $admin) {
            throw new PermissionDenied(false, 'Bu işlem için firma yöneticisi veya firma sahibi olmanız gerekir.');
        }

        return $owner;
    }

    public function allowsManager(int $companyId, int $actor): bool
    {
        try {
            $this->authorizeManager($companyId, $actor);
        } catch (PermissionDenied|NotFoundHttpException) {
            return false;
        }

        return true;
    }

    public function authorize(User $user, int $companyId, string $permission): void
    {
        $effects = DB::table('company_memberships as membership')
            ->leftJoin('company_profile_assignments as assignment', function ($join): void {
                $join->on('assignment.company_id', '=', 'membership.company_id')
                    ->on('assignment.user_id', '=', 'membership.user_id');
            })
            ->leftJoin('profile_permissions as rule', function ($join) use ($permission): void {
                $join->on('rule.profile_id', '=', 'assignment.profile_id')
                    ->where('rule.permission', '=', $permission);
            })
            ->where('membership.company_id', $companyId)
            ->where('membership.user_id', $user->getKey())
            ->where('membership.active', true)
            ->distinct()
            ->pluck('rule.effect');

        $this->decision->authorize(
            $permission,
            $effects->isNotEmpty(),
            $effects->containsStrict('grant') ? [$permission] : [],
            $effects->containsStrict('deny') ? [$permission] : [],
        );
    }

    public function allows(User $user, int $companyId, string $permission): bool
    {
        try {
            $this->authorize($user, $companyId, $permission);
        } catch (PermissionDenied|NotFoundHttpException) {
            return false;
        }

        return true;
    }
}
