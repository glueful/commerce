<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Pricing;

use Glueful\Validation\ValidationException;

/**
 * One operator-given discount on a draft line or a whole draft (manual draft discounts design
 * §3): an `amount` in minor units or a `percentage` in basis points, with the operator's
 * reason. The actor and timestamp are recorded beside it on the row, never taken from input.
 */
final readonly class ManualDiscount
{
    public const AMOUNT = 'amount';
    public const PERCENTAGE = 'percentage';
    public const TYPES = [self::AMOUNT, self::PERCENTAGE];

    private const MAX_REASON_LENGTH = 255;

    public function __construct(
        public string $type,
        public int $value,
        public string $reason = '',
    ) {
    }

    /**
     * The discount this request asks for: `null` removes it, an object sets or replaces it.
     * Errors are 422s on `{$field}.type`, `{$field}.value` and `{$field}.reason`.
     */
    public static function fromInput(mixed $raw, string $field = 'manual_discount'): ?self
    {
        if ($raw === null) {
            return null;
        }
        if (!is_array($raw)) {
            throw ValidationException::forField($field, "{$field} must be an object or null.");
        }

        $type = is_string($raw['type'] ?? null) ? $raw['type'] : '';
        if (!in_array($type, self::TYPES, true)) {
            throw ValidationException::forField("{$field}.type", 'type must be one of: amount, percentage.');
        }

        $value = $raw['value'] ?? null;
        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }
        $max = $type === self::PERCENTAGE ? 10000 : PHP_INT_MAX;
        if (!is_int($value) || $value < 1 || $value > $max) {
            throw ValidationException::forField(
                "{$field}.value",
                $type === self::PERCENTAGE
                    ? 'value must be an integer from 1 to 10000 basis points.'
                    : 'value must be a positive integer in minor units.'
            );
        }

        $reason = is_string($raw['reason'] ?? null) ? trim($raw['reason']) : '';
        if ($reason === '' || mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            throw ValidationException::forField(
                "{$field}.reason",
                'reason is required and must be at most 255 characters.'
            );
        }

        return new self($type, $value, $reason);
    }

    /**
     * The discount stored on a `commerce_orders` or `commerce_order_lines` row, or null.
     *
     * @param array<string,mixed> $row
     */
    public static function fromRow(array $row): ?self
    {
        $type = $row['manual_discount_type'] ?? null;
        if (!is_string($type) || !in_array($type, self::TYPES, true)) {
            return null;
        }

        return new self(
            $type,
            (int) ($row['manual_discount_value'] ?? 0),
            (string) ($row['manual_discount_reason'] ?? '')
        );
    }

    /**
     * The row columns that store `$discount` (all null to clear it).
     *
     * @return array{manual_discount_type: ?string, manual_discount_value: ?int,
     *     manual_discount_reason: ?string, manual_discount_actor_uuid: ?string,
     *     manual_discount_at: ?string}
     */
    public static function columns(?self $discount, ?string $actorUuid, string $at): array
    {
        return [
            'manual_discount_type' => $discount?->type,
            'manual_discount_value' => $discount?->value,
            'manual_discount_reason' => $discount?->reason,
            'manual_discount_actor_uuid' => $discount === null ? null : $actorUuid,
            'manual_discount_at' => $discount === null ? null : $at,
        ];
    }

    /**
     * The published shape (`{type, value, reason, actor_uuid, at}`) of a row's discount, or null.
     *
     * @param array<string,mixed> $row
     * @return array{type: string, value: int, reason: string, actor_uuid: ?string, at: ?string}|null
     */
    public static function project(array $row): ?array
    {
        $discount = self::fromRow($row);
        if ($discount === null) {
            return null;
        }

        return [
            'type' => $discount->type,
            'value' => $discount->value,
            'reason' => $discount->reason,
            'actor_uuid' => isset($row['manual_discount_actor_uuid'])
                ? (string) $row['manual_discount_actor_uuid']
                : null,
            'at' => isset($row['manual_discount_at']) ? (string) $row['manual_discount_at'] : null,
        ];
    }

    /**
     * What this discount takes off `$base`, never more than `$base` (never below zero). A
     * percentage rounds half up, as a percentage code does.
     */
    public function amountOn(int $base): int
    {
        if ($base <= 0) {
            return 0;
        }
        $amount = $this->type === self::PERCENTAGE
            ? intdiv($base * $this->value + 5000, 10000)
            : $this->value;

        return min($amount, $base);
    }
}
