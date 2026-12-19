<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionManager;
use Elcreator\aFina\Connections\ConnectionSaved;
use Elcreator\aFina\Security\CryptException;
use Illuminate\Console\Command;

/**
 * Shared parts of `afina:connection:*`. Every command calls {@see ConnectionManager}, the same
 * service as the manager module and the agent tools. Secrets never come as arguments, which
 * would end up in the shell history and the process list: they are read from standard input
 * (a JSON object or `key=value` lines) or from named environment variables.
 */
abstract class ConnectionCommand extends Command
{
    public const ACTOR = 'cli';

    public const COMMANDS = [
        ConnectionCreateCommand::class, ConnectionUpdateCommand::class, ConnectionCredentialsCommand::class, ConnectionDisableCommand::class,
        ConnectionEnableCommand::class, ConnectionDeleteCommand::class, ConnectionTestCommand::class,
        ConnectionChoicesCommand::class,
    ];

    /** @var resource|null where secrets are read from; standard input when null */
    public static $secretInput = null;

    /** @var (\Closure(string): ?string)|null reads an environment variable; getenv() when null */
    public static ?\Closure $env = null;

    abstract protected function perform(ConnectionManager $manager): int;

    public function handle(ConnectionManager $manager): int
    {
        try {
            return $this->perform($manager);
        } catch (ConnectionException|CryptException $e) {
            // Refusals name fields and ids only, never secret values; Crypt messages are fixed texts.
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * `--config=key=value` options as an array.
     *
     * @return array<string, string>
     */
    protected function pairs(string $option): array
    {
        $out = [];

        foreach ((array) $this->option($option) as $pair) {
            [$key, $value] = array_pad(explode('=', (string) $pair, 2), 2, null);

            if ($value === null || trim((string) $key) === '') {
                throw new ConnectionException("--{$option} takes key=value.");
            }

            $out[trim((string) $key)] = $value;
        }

        return $out;
    }

    /**
     * Secrets from standard input when $stdin, and from `--{$envOption}=secret=ENV_NAME`.
     *
     * @return array<string, string>
     */
    protected function secrets(bool $stdin, string $envOption): array
    {
        $values = $stdin ? self::parseSecrets((string) stream_get_contents(self::$secretInput ?? STDIN)) : [];

        foreach ($this->pairs($envOption) as $field => $name) {
            $value = (self::$env ?? static fn (string $n) => is_string(getenv($n)) ? getenv($n) : ($_ENV[$n] ?? null))($name);

            if (!is_string($value) || $value === '') {
                throw new ConnectionException("The environment variable {$name} is not set.");
            }

            $values[$field] = $value;
        }

        return $values;
    }

    /** @return array<string, string> */
    public static function parseSecrets(string $text): array
    {
        $text = trim($text);

        if ($text === '') {
            return [];
        }

        if (str_starts_with($text, '{')) {
            $decoded = json_decode($text, true);

            if (!is_array($decoded)) {
                throw new ConnectionException('Standard input is not a valid JSON object.');
            }

            return array_map(static fn ($v) => is_scalar($v) ? (string) $v : '', $decoded);
        }

        $out = [];

        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
                continue;
            }

            [$key, $value] = array_pad(explode('=', $line, 2), 2, null);

            if ($value === null) {
                throw new ConnectionException('Each line of standard input is key=value.');
            }

            $out[trim($key)] = $value;
        }

        return $out;
    }

    protected function revision(?string $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (!ctype_digit($value)) {
            throw new ConnectionException('--revision is a number.');
        }

        return (int) $value;
    }

    protected function report(ConnectionSaved $saved): int
    {
        $c = $saved->connection;
        $this->line("Connection {$c->id()}: {$c->provider()} {$c->environment()} " . ($c->accountKey() === '' ? '-' : $c->accountKey())
            . ", status {$c->status()}, config revision {$c->configRevision()}, credentials " . ($c->hasCredentials() ? 'stored' : 'missing') . '.');

        if ($saved->check !== null && $saved->check->message !== '') {
            $this->line('Check: ' . $saved->check->message);
        }

        if ($saved->missing !== []) {
            $this->warn('Missing: ' . implode(', ', $saved->missing) . '. Secrets: afina:connection:credentials ' . $c->id() . ' --stdin.');
        }

        return $saved->check === null || in_array($saved->check->status, ['active', 'degraded', 'pending_auth'], true) ? self::SUCCESS : self::FAILURE;
    }
}
