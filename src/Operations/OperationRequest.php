<?php

namespace Elcreator\aFina\Operations;

use Elcreator\aFina\Events\Jcs;
use Elcreator\aFina\Events\JcsException;

/**
 * One request for a recoverable operation.
 *
 * The hash covers what the effect does and where: class, scope, connection,
 * environment, account, target and the canonical body. Actor, correlation,
 * causation and authorization are left out, so a retry by another worker or
 * user with the same request replays it.
 */
final readonly class OperationRequest
{
    /** sha256 hex of the canonical request. */
    public string $hash;

    /**
     * @param array<array-key, mixed> $body canonical request body (JCS-encodable, no volatile timestamps)
     * @param list<string> $secretKeys body keys masked before the request is stored
     */
    public function __construct(
        public string $idempotencyKey,
        public OperationClass $class,
        public array $body = [],
        public string $scope = '',
        public string $connectionId = '',
        public string $environment = '',
        public string $accountKey = '',
        public string $target = '',
        public ?string $actorId = null,
        public ?string $correlationId = null,
        public ?string $causationId = null,
        public RecoveryStrategy $recovery = RecoveryStrategy::NONE,
        public array $secretKeys = [],
        public ?LocalAuthorization $authorization = null,
    ) {
        // No surrounding whitespace: MySQL compares it away, SQLite does not.
        if ($idempotencyKey === '' || $idempotencyKey !== trim($idempotencyKey) || !mb_check_encoding($idempotencyKey, 'UTF-8')) {
            throw new \InvalidArgumentException('An idempotency key is a non-empty UTF-8 string without surrounding whitespace.');
        }

        // Column widths: MySQL would reject or truncate longer values, and a truncated key could match another request.
        foreach ([
            'idempotency key' => [$idempotencyKey, 191],
            'scope' => [$scope, 64],
            'connection id' => [$connectionId, 36],
            'environment' => [$environment, 32],
            'account key' => [$accountKey, 191],
            'target' => [$target, 191],
            'actor id' => [(string) $actorId, 64],
            'correlation id' => [(string) $correlationId, 64],
            'causation id' => [(string) $causationId, 64],
        ] as $name => [$value, $max]) {
            if (strlen($value) > $max) {
                throw new \InvalidArgumentException("The {$name} is at most {$max} bytes.");
            }
        }

        $this->hash = $this->hashWith($accountKey);
    }

    /** The hash of this request under another account key, e.g. the provisional one it replaced. */
    public function hashWith(string $accountKey): string
    {
        try {
            return hash('sha256', Jcs::encode([
                'class' => $this->class->value,
                'scope' => $this->scope,
                'connection_id' => $this->connectionId,
                'environment' => $this->environment,
                'account_key' => $accountKey,
                'target' => $this->target,
                'body' => $this->body,
            ]));
        } catch (JcsException $e) {
            throw new \InvalidArgumentException('The request body is not canonical JSON: ' . $e->getMessage(), 0, $e);
        }
    }
}
