<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Contracts;

use Glueful\Bootstrap\ApplicationContext;
use Symfony\Component\HttpFoundation\Request;

/**
 * Host-supplied yes/no rule for cost visibility and cost editing on Commerce's ADMIN API.
 *
 * Commerce owns the list of cost-class fields ({@see \Glueful\Extensions\Commerce\Support\CostFields})
 * and the enforcement ({@see \Glueful\Extensions\Commerce\Http\Middleware\CostAccessMiddleware},
 * attached by Commerce itself to every admin catalog route on every mount). A host only answers
 * the two questions below for the current, already-authenticated admin request -- typically from
 * its own staff permissions ("View costs" / "Edit costs").
 *
 * The engine default ({@see \Glueful\Extensions\Commerce\Support\AllowAllCostAccess}) answers yes
 * to both, so Commerce's native behaviour is unchanged until a host rebinds this contract id.
 * The seller (marketplace vendor) surface and the storefront never consult this policy: a seller
 * always sees its own cost, and the storefront never carries cost at all.
 */
interface CostAccessPolicy
{
    /** False strips every cost-class field from the admin JSON response, at any depth. */
    public function canViewCost(ApplicationContext $context, Request $request): bool;

    /** False refuses (403, nothing written) an admin write whose payload carries any cost-class field. */
    public function canEditCost(ApplicationContext $context, Request $request): bool;
}
