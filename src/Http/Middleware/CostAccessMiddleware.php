<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Http\Middleware;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Extensions\Commerce\Contracts\CostAccessPolicy;
use Glueful\Extensions\Commerce\Support\CostFields;
use Glueful\Http\Response;
use Glueful\Routing\RouteMiddleware;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * `commerce_cost_access`: enforces the host's {@see CostAccessPolicy} over the cost-class
 * fields listed in {@see CostFields}. Commerce attaches it itself to every admin catalog route
 * on every mount ({@see \Glueful\Extensions\Commerce\Http\Routing\AdminRouteCatalog::mount()})
 * and to the marketplace admin group, so a host cannot forget it.
 *
 * - Request side (writes only -- POST/PUT/PATCH/DELETE): a JSON body, form body, or query
 *   string carrying any cost-class key at any depth is refused with 403 BEFORE the controller
 *   runs (nothing is written) unless the policy allows editing cost. The same write without
 *   cost fields passes through untouched.
 * - Response side: unless the policy allows viewing cost, every cost-class key is removed
 *   from a JSON response at any depth. Binary/streamed and non-JSON responses pass through
 *   unchanged. A non-Response controller result that cannot be inspected fails closed (500)
 *   rather than leaking.
 */
final class CostAccessMiddleware implements RouteMiddleware
{
    public const ALIAS = 'commerce_cost_access';

    private const WRITE_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public function __construct(
        private ApplicationContext $context,
        private CostAccessPolicy $policy,
    ) {
    }

    public function handle(Request $request, callable $next, mixed ...$params): mixed
    {
        if (
            in_array(strtoupper($request->getMethod()), self::WRITE_METHODS, true)
            && $this->requestCarriesCost($request)
            && !$this->policy->canEditCost($this->context, $request)
        ) {
            return Response::forbidden('You are not allowed to set cost fields.');
        }

        $result = $next($request);

        if ($this->policy->canViewCost($this->context, $request)) {
            return $result;
        }

        return $this->redact($result);
    }

    private function requestCarriesCost(Request $request): bool
    {
        $content = $request->getContent();
        if (is_string($content) && $content !== '') {
            $decoded = json_decode($content, true);
            if (CostFields::containsAny($decoded)) {
                return true;
            }
        }

        return CostFields::containsAny($request->request->all())
            || CostFields::containsAny($request->query->all());
    }

    private function redact(mixed $result): mixed
    {
        if (is_array($result)) {
            return CostFields::strip($result);
        }

        if (!$result instanceof HttpResponse) {
            // A ResponseData/collection/resource the router would serialize later: this
            // middleware cannot see its final JSON, so it refuses rather than leak.
            return Response::error('The response could not be checked for cost fields.', 500);
        }

        if ($result instanceof BinaryFileResponse || $result instanceof StreamedResponse) {
            return $result;
        }

        $contentType = (string) $result->headers->get('Content-Type', '');
        if (!str_contains(strtolower($contentType), 'json')) {
            return $result;
        }

        $content = $result->getContent();
        if (!is_string($content) || $content === '') {
            return $result;
        }

        $decoded = json_decode($content);
        if (json_last_error() !== JSON_ERROR_NONE || !CostFields::containsAny($decoded)) {
            return $result;
        }

        $flags = $result instanceof JsonResponse ? $result->getEncodingOptions() : 0;
        $encoded = json_encode(CostFields::strip($decoded), $flags | JSON_THROW_ON_ERROR);
        $result->setContent($encoded);

        return $result;
    }
}
