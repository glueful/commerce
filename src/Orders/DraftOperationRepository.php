<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Orders;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Validation\ValidationException;

/**
 * The draft line operation ID ledger, `commerce_order_draft_operations` (migration 030).
 * {@see DraftOrderService::addLine()} and {@see DraftOrderService::updateLine()} record an
 * applied request that carried an `operation_id` here, in the same transaction as the line
 * change, and look a repeat up here before anything else is checked.
 *
 * A record is keyed by tenant, draft and operation ID, and carries the operation's kind, the
 * line it created or changed, and a fingerprint of the request, so the same ID sent with a
 * different change is told apart from a retry.
 */
final class DraftOperationRepository
{
    public const KIND_ADD_LINE = 'add_line';
    public const KIND_UPDATE_LINE = 'update_line';

    private const TABLE = 'commerce_order_draft_operations';
    private const ID_PATTERN = '/^[A-Za-z0-9._:-]{1,64}$/';

    /**
     * The request's `operation_id`, or null when it carries none.
     *
     * @param array<string,mixed> $input
     * @throws ValidationException when present but not 1-64 of `A-Z a-z 0-9 . _ : -`
     */
    public static function operationId(array $input): ?string
    {
        $raw = $input['operation_id'] ?? null;
        if ($raw === null) {
            return null;
        }
        if (!is_string($raw) || preg_match(self::ID_PATTERN, $raw) !== 1) {
            throw ValidationException::forField(
                'operation_id',
                'operation_id must be 1-64 characters of letters, digits, ".", "_", ":" or "-".'
            );
        }

        return $raw;
    }

    /**
     * What the operation asks for: its kind, the line it targets (update) and the request
     * body without `operation_id` and `expected_revision`, keys sorted at every depth. The
     * revision is left out on purpose: a retry carrying the revision it was first sent with is
     * the same operation even though the draft has moved on.
     *
     * @param array<string,mixed> $input
     */
    public static function fingerprint(string $kind, ?string $lineUuid, array $input): string
    {
        unset($input['operation_id'], $input['expected_revision']);

        return hash('sha256', json_encode(
            ['kind' => $kind, 'line' => $lineUuid, 'input' => self::canonical($input)],
            JSON_THROW_ON_ERROR
        ));
    }

    /** @return array<string,mixed>|null */
    public function find(ApplicationContext $context, string $tenant, string $orderUuid, string $operationId): ?array
    {
        return db($context)->table(self::TABLE)
            ->where('tenant_uuid', '=', $tenant)
            ->where('order_uuid', '=', $orderUuid)
            ->where('operation_id', '=', $operationId)
            ->first();
    }

    public function record(
        ApplicationContext $context,
        string $tenant,
        string $orderUuid,
        string $operationId,
        string $kind,
        string $lineUuid,
        string $fingerprint
    ): void {
        db($context)->table(self::TABLE)->insert([
            'tenant_uuid' => $tenant,
            'order_uuid' => $orderUuid,
            'operation_id' => $operationId,
            'kind' => $kind,
            'line_uuid' => $lineUuid,
            'request_fingerprint' => $fingerprint,
            'created_at' => db($context)->getDriver()->formatDateTime(),
        ]);
    }

    public function deleteForOrder(ApplicationContext $context, string $tenant, string $orderUuid): void
    {
        db($context)->table(self::TABLE)
            ->where('tenant_uuid', '=', $tenant)
            ->where('order_uuid', '=', $orderUuid)
            ->delete();
    }

    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonical(...), $value);
    }
}
