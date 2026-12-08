<?php

namespace App\Authorization;

use App\Exceptions\PermissionDenied;

final class PermissionDecision
{
    /**
     * Grant and denial lists must come from server-loaded profiles for the active company.
     *
     * @param  list<string>  $grants
     * @param  list<string>  $denials
     */
    public function authorize(
        string $permission,
        bool $withinCompanyScope,
        array $grants,
        array $denials,
    ): void {
        if (! $withinCompanyScope) {
            abort(404);
        }

        $explicitlyDenied = in_array($permission, $denials, true);

        if ($explicitlyDenied || ! in_array($permission, $grants, true)) {
            throw new PermissionDenied($explicitlyDenied);
        }
    }
}
