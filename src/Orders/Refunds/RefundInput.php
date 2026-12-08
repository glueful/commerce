<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Orders\Refunds;

final class RefundInput
{
    /**
     * `$restock` is the refund-wide default; a line may set its own `restock`, which wins for
     * that line. A line that omits it (or sets it to null) inherits `$restock`.
     *
     * @param list<array{order_line_uuid:string,quantity:int,amount:int,restock?:bool|null}> $lines
     */
    public function __construct(
        public readonly ?int $amount,
        public readonly ?string $reason,
        public readonly array $lines,
        public readonly bool $restock,
    ) {
    }
}
