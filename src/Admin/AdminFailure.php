<?php

namespace Elcreator\aFina\Admin;

/**
 * A refused or failed call of {@see Operations}: the agent tools turn it into a tool error, the
 * module pages into a notice. The message never carries secrets or personal data.
 */
final class AdminFailure extends \RuntimeException
{
    /** @param array<string, mixed> $extra `candidates` (id and title only) or other keys */
    public function __construct(public readonly string $error, string $message, public readonly int $status = 422, public readonly array $extra = [])
    {
        parent::__construct($message);
    }

    public static function forbidden(string $message): self
    {
        return new self('forbidden', $message, 403);
    }

    public static function notFound(string $message, array $extra = []): self
    {
        return new self('not_found', $message, 404, $extra);
    }

    public static function invalid(string $field, string $message): self
    {
        return new self('invalid', $message, 422, ['errors' => [$field => [$message]]]);
    }

    public static function refused(string $message, int $status = 409): self
    {
        return new self('refused', $message, $status);
    }

    /** The state changed or does not allow the action; re-read and decide again. */
    public static function conflict(string $message, array $extra = []): self
    {
        return new self('afina.conflict', $message, 409, $extra);
    }

    /**
     * The JSON object of the error result, in the shape of an agent tool error.
     *
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        $payload = ['ok' => false, 'error' => $this->error, 'message' => $this->getMessage(), 'status' => $this->status];

        foreach ($this->extra as $key => $value) {
            $payload[$key] ??= $value;
        }

        if (isset($payload['candidates']) && is_array($payload['candidates'])) {
            $payload['candidates'] = array_slice(array_values($payload['candidates']), 0, 10);
        }

        return $payload;
    }
}
