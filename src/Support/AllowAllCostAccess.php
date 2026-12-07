<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Support;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Commerce\Contracts\CostAccessPolicy;
use Symfony\Component\HttpFoundation\Request;

/**
 * The ENGINE DEFAULT binding for {@see CostAccessPolicy}: every admin that passed the route's
 * own scope/permission gate may see and set cost -- Commerce's native behaviour. A host with
 * staff-level cost permissions rebinds `CostAccessPolicy::class`; its definition wins outright.
 */
final class AllowAllCostAccess implements CostAccessPolicy
{
    public function canViewCost(ApplicationContext $context, Request $request): bool
    {
        return true;
    }

    public function canEditCost(ApplicationContext $context, Request $request): bool
    {
        return true;
    }
}
