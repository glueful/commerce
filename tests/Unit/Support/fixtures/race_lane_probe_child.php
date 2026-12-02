<?php

/**
 * Probe child for ServerRaceLaneTest: same argv contract as the race children
 * (1=config JSON, 2=action, 3=args JSON), no database.
 *  - sleep: sleeps `args.ms`, then prints {"ok":true}
 *  - garbage: prints text that is not JSON, and a line on stderr
 *  - result: prints {"ok":true,"echo":args.value}
 *  - signal: writes {"session":7,"phase":"held","step":0} to `args.signal`,
 *    sleeps `args.ms`, then prints {"ok":true}
 */

declare(strict_types=1);

[, , $action, $argsJson] = $argv;
/** @var array<string,mixed> $args */
$args = json_decode($argsJson, true, 512, JSON_THROW_ON_ERROR);

match ($action) {
    'sleep' => (static function () use ($args): void {
        usleep((int) $args['ms'] * 1000);
        echo json_encode(['ok' => true], JSON_THROW_ON_ERROR);
    })(),
    'garbage' => (static function (): void {
        fwrite(STDERR, 'probe stderr line');
        echo 'PHP Fatal error: not a JSON result';
    })(),
    'result' => (static function () use ($args): void {
        echo json_encode(['ok' => true, 'echo' => $args['value']], JSON_THROW_ON_ERROR);
    })(),
    'signal' => (static function () use ($args): void {
        file_put_contents((string) $args['signal'], json_encode(['session' => 7, 'phase' => 'held', 'step' => 0]));
        usleep((int) $args['ms'] * 1000);
        echo json_encode(['ok' => true], JSON_THROW_ON_ERROR);
    })(),
    default => throw new \RuntimeException("Unknown action: {$action}"),
};
