<?php

declare(strict_types=1);

namespace Glueful\Extensions\Commerce\Tests\Support;

use Glueful\Database\Connection;
use Glueful\Database\QueryLogger;
use Psr\Log\AbstractLogger;

/**
 * Records what the framework's TransactionManager logs (e.g. "Transaction
 * failed" at error level, or each replay of a retryable failure). The manager
 * writes through the connection's own QueryLogger, which has no public
 * accessor, so {@see self::attach()} reaches it by reflection and points it at
 * this spy.
 */
final class TransactionLogSpy extends AbstractLogger
{
    /** The manager's warning before it replays a retryable failure (one per replay). */
    public const RETRYING = 'Transaction deadlock detected, retrying';

    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    public array $records = [];

    public static function attach(Connection $connection): self
    {
        $manager = $connection->getTransactionManager();
        $logger = (new \ReflectionProperty($manager, 'logger'))->getValue($manager);
        if (!$logger instanceof QueryLogger) {
            throw new \LogicException('The transaction manager has no QueryLogger.');
        }

        $spy = new self();
        $logger->setLogger($spy);

        return $spy;
    }

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $this->records[] = [
            'level' => $level instanceof \UnitEnum ? strtolower($level->name) : strtolower((string) $level),
            'message' => (string) $message,
            'context' => $context,
        ];
    }

    /**
     * The failure behind each replay the outermost transaction made, in order:
     * the manager logs {@see self::RETRYING} with the failure's message (for a
     * deadlock its SQLSTATE: `40P01` on PostgreSQL, MySQL error `1213`) before
     * it runs the work again. Its count is how many times the work was replayed.
     *
     * @return list<string>
     */
    public function retries(): array
    {
        $retries = [];
        foreach ($this->records as $record) {
            if ($record['message'] === self::RETRYING) {
                $retries[] = (string) ($record['context']['error'] ?? '');
            }
        }

        return $retries;
    }

    /** @return list<string> messages logged at error level or above */
    public function errors(): array
    {
        return array_values(array_map(
            static fn (array $record): string => $record['message'],
            array_filter(
                $this->records,
                static fn (array $record): bool => in_array(
                    $record['level'],
                    ['error', 'critical', 'alert', 'emergency'],
                    true
                )
            )
        ));
    }
}
