<?php

namespace Elcreator\aFina\Admin;

use Elcreator\aFina\BuyerMail\PackageMails;
use Elcreator\aFina\Security\Permissions;
use Elcreator\aFina\Support\Label;
use Illuminate\Container\Container;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The e-mails of other packages for the E-mail tab, read only: one entry per attempt, to a masked address. */
final class PackageMailLog
{
    public function __construct(private Container $app, private Access $access)
    {
    }

    /**
     * @param array<string, string> $a `package`, `order` (an order or a reference), `page`
     * @return ?array{total: int, page: int, has_more: bool, packages: list<string>, emails: list<array<string, mixed>>} null before the migration
     */
    public function list(array $a): ?array
    {
        $this->access->require(Permissions::VIEW);

        if (!Schema::hasTable(PackageMails::TABLE)) {
            return null;
        }

        $page = max(1, min(100000, (int) ($a['page'] ?? 1)));
        $query = DB::table(PackageMails::TABLE);

        if (($package = $a['package'] ?? '') !== '') {
            $query->where('package', $package);
        }

        if (($order = $a['order'] ?? '') !== '') {
            $query->where(static fn (Builder $q) => $q->where('local_id', $order)->orWhere('reference', $order));
        }

        $total = (clone $query)->count();

        return ['total' => $total, 'page' => $page, 'has_more' => $page * Operations::PAGE_LIMIT < $total,
            'packages' => DB::table(PackageMails::TABLE)->distinct()->orderBy('package')->pluck('package')->all(),
            'emails' => $query->orderByDesc('id')->offset(($page - 1) * Operations::PAGE_LIMIT)->limit(Operations::PAGE_LIMIT)->get()->map($this->view(...))->all()];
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
