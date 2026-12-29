<?php

namespace Elcreator\aFina\Admin;

use Elcreator\aFina\BuyerMail\BuyerMail;
use Elcreator\aFina\BuyerMail\PackageMails;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Support\Label;
use Illuminate\Container\Container;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The e-mails of other packages for the E-mail tab and the agent tool, read only: one entry per attempt, to a masked address. */
final class PackageMailLog
{
    public function __construct(private Container $app, private Access $access)
    {
    }

    private const FILTERS = ['package' => 128, 'order' => 191, 'status' => 16, 'environment' => 32];
    private const KNOWN = ['status' => [BuyerMail::SENT, BuyerMail::FAILED, BuyerMail::UNCONFIRMED], 'environment' => ['live', 'test']];

    /**
     * What list() gives, for the agent tool: a filter it does not understand is refused, not ignored.
     *
     * @param array<string, mixed> $a as list()
     * @return array<string, mixed>
     */
    public function forAgent(array $a): array
    {
        $this->access->require(Permissions::VIEW);
        $clean = [];

        foreach (self::FILTERS as $key => $max) {
            $value = $a[$key] ?? '';
            $clean[$key] = is_scalar($value) && strlen($value = trim((string) $value)) <= $max ? $value : throw AdminFailure::invalid($key, "{$key} is a text of at most {$max} bytes.");

            if ($value !== '' && !in_array($value, self::KNOWN[$key] ?? [$value], true)) {
                throw AdminFailure::invalid($key, "{$key} is one of " . implode(', ', self::KNOWN[$key]) . '.');
            }
        }

        foreach (['page' => 1, 'limit' => 20] as $key => $default) {
            $value = ($a[$key] ?? '') === '' ? $default : $a[$key];
            $clean[$key] = is_numeric($value) ? (string) (int) $value : throw AdminFailure::invalid($key, "{$key} is a number.");
        }

        return $this->list($clean) ?? throw AdminFailure::refused('The table of e-mails of other packages is missing; run the migrations.');
    }

    /**
     * @param array<string, string> $a `package`, `order` (an order or a reference), `status`, `environment`, `page`, `limit`
     * @return ?array{total: int, page: int, limit: int, has_more: bool, packages: list<string>, emails: list<array<string, mixed>>} null before the migration
     */
    public function list(array $a): ?array
    {
        $this->access->require(Permissions::VIEW);

        if (!Schema::hasTable(PackageMails::TABLE)) {
            return null;
        }

        $page = max(1, min(100000, (int) ($a['page'] ?? 1)));
        $limit = max(1, min(Operations::PAGE_LIMIT, (int) ($a['limit'] ?? Operations::PAGE_LIMIT)));
        $query = DB::table(PackageMails::TABLE);

        foreach (['package' => 'package', 'status' => 'outcome', 'environment' => 'environment'] as $key => $column) {
            if (($value = $a[$key] ?? '') !== '') {
                $query->where($column, $value);
            }
        }

        if (($order = $a['order'] ?? '') !== '') {
            $query->where(static fn (Builder $q) => $q->where('local_id', $order)->orWhere('reference', $order));
        }

        $total = (clone $query)->count();

        return ['total' => $total, 'page' => $page, 'limit' => $limit, 'has_more' => $page * $limit < $total,
            'packages' => DB::table(PackageMails::TABLE)->distinct()->orderBy('package')->pluck('package')->all(),
            'emails' => $query->orderByDesc('id')->offset(($page - 1) * $limit)->limit($limit)->get()->map($this->view(...))->all()];
    }

    /** @return array<string, mixed> */
    private function view(object $r): array
    {
        return [
            'at' => gmdate('Y-m-d\TH:i:s\Z', (int) $r->recorded_ts),
            'zone' => $r->day_zone,
            'package' => (string) $r->package,
            // A composer name is no namespace of translations.
            'kind' => str_contains((string) $r->package, '/') ? (string) $r->kind : Label::resolve($this->app, "{$r->package}::global.mail_kind_{$r->kind}", (string) $r->kind),
            'audience' => (string) $r->audience,
            'environment' => (string) $r->environment,
            'order' => $r->local_id,
            'reference' => $r->reference,
            'to' => $r->address_masked,
            'status' => (string) $r->outcome,
            'error_code' => $r->error_code,
        ];
    }
}
