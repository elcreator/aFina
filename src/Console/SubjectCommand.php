<?php

namespace Elcreator\aFina\Console;

use Elcreator\aFina\Privacy\CmsUsers;
use Elcreator\aFina\Privacy\SharedSubject;
use Elcreator\aFina\Privacy\SubjectData;
use Elcreator\aFina\Privacy\SubjectSelector;
use Illuminate\Console\Command;

/**
 * Shared subject options of afina:subject:find|export|erase. `--email` and `--user` (or
 * `--local=evo_user:<id>`) also name the subject to other packages (evo.SubjectData); here the email
 * is matched like an external id and the user as the local identity `evo_user:<id>`. Without a user named, the
 * Evolution CMS users holding that email stand for it ({@see CmsUsers}).
 */
abstract class SubjectCommand extends Command
{
    /** The evo.SubjectData action of this command. */
    protected const SHARED_ACTION = 'find';

    public const SUBJECT_OPTIONS = '
        {--local=* : Local identity as type:id}
        {--external=* : External id}
        {--email= : Email address, also asked of other packages}
        {--user= : Evolution CMS user id, also asked of other packages}
        {--provider= : Limit refs to a provider}';

    /** @var list<string>|null users matched by --email, looked up once per run */
    private ?array $emailUsers = null;

    protected function subject(): ?SubjectSelector
    {
        // A command instance may run more than once (Artisan::call, the scheduler).
        $this->emailUsers = null;
        $email = $this->email();
        $user = $this->user();

        if ($email === false || $user === false) {
            $this->error('--email takes an email address and --user a positive user id.');

            return null;
        }

        try {
            $this->emailUsers();
        } catch (\OverflowException $e) {
            $this->error($e->getMessage() . ' Name the user with --user.');

            return null;
        }

        if (count($this->userIds()) > 1 && SharedSubject::hasListeners() && SharedSubject::shares(static::SHARED_ACTION)) {
            $this->error($this->emailUsers() === []
                ? 'Other packages are asked about one Evolution CMS user at a time: name one user per run.'
                : sprintf('--email matches Evolution CMS users %s, and other packages are asked about one user at a time: name one with --user.', implode(', ', $this->emailUsers())));

            return null;
        }

        try {
            return SubjectSelector::parse(
                [...array_map('strval', (array) $this->option('local')), ...($user === null ? [] : ['evo_user:' . $user]),
                    ...array_map(static fn (string $id) => 'evo_user:' . $id, $this->emailUsers())],
                [...array_map('strval', (array) $this->option('external')), ...($email === null ? [] : [$email])],
                (string) $this->option('provider'),
            );
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage() . ' Use --local=type:id, --external=id, --email or --user.');

            return null;
        }
    }

    /** @return array{email: ?string, user_id: ?string, external_ids: list<string>} */
    protected function sharedSubject(): array
    {
        return SharedSubject::subject($this->email() ?: null, $this->userIds()[0] ?? null, array_values(array_map('strval', (array) $this->option('external'))));
    }

    /**
     * The Evolution CMS user ids the subject is named by: --user and any --local=evo_user:<id>, else the users --email matches.
     *
     * @return list<string>
     */
    private function userIds(): array
    {
        return $this->namedUsers() ?: $this->emailUsers();
    }

    /**
     * Users matched by --email when no user is named; empty otherwise.
     *
     * @return list<string>
     */
    protected function emailUsers(): array
    {
        if ($this->emailUsers === null) {
            $email = $this->email();
            $this->emailUsers = $this->looksUpEmail() ? CmsUsers::idsByEmail((string) $email) : [];
        }

        return $this->emailUsers;
    }

    /** Whether --email is looked up in the Evolution CMS users: given, and no user named. */
    protected function looksUpEmail(): bool
    {
        return is_string($this->email()) && $this->namedUsers() === [];
    }

    /** Which users --email matched, or that none did; nothing when a user was named. */
    protected function emailUsersLine(): void
    {
        if (!$this->looksUpEmail()) {
            return;
        }

        $ids = $this->emailUsers();

        $this->line($ids === []
            ? 'No Evolution CMS user has this email.'
            : sprintf('Evolution CMS user%s %s matched by --email.', count($ids) > 1 ? 's' : '', implode(', ', $ids)));
    }

    /** @return list<string> */
    private function namedUsers(): array
    {
        $ids = $this->user() ? [$this->user()] : [];

        foreach ((array) $this->option('local') as $local) {
            if (preg_match('/^evo_user:([1-9][0-9]{0,18})$/D', trim((string) $local), $m) === 1) {
                $ids[] = $m[1];
            }
        }

        return array_values(array_unique($ids));
    }

    /** Package answers, one line each, after a heading; nothing when no package answered. */
    protected function packageLines(array $answers, string $field = 'found'): void
    {
        if ($answers === []) {
            return;
        }

        $this->line('Other packages:');

        foreach ($answers as $a) {
            if ($a['package'] === null) {
                $this->line(sprintf('%-17s %s', 'listener #' . $a['listener'], $a['error'] . (isset($a['exception']) ? ' (' . $a['exception'] . ')' : '')));
            } else {
                $this->line(sprintf('%-17s %d%s', $a['package'], $a[$field] ?? 0, $a['locations'] === [] ? '' : ' (' . implode(', ', $a['locations']) . ')'));
            }
        }
    }

    /** Said only where a package listens, so a site without one sees no change. */
    /**
     * Rows holding an id of the subject without a typed match: primary key and reason only, never content.
     *
     * @param array<string, array{rows: list<array{id: string, reason: string}>, overflow: int, next?: ?string}> $review
     */
    protected function reviewLines(array $review, bool $erased = false, ?string $erasureId = null): void
    {
        $total = array_sum(array_map(static fn (array $r) => count($r['rows']) + $r['overflow'], $review));
        $this->line(sprintf('%-17s %d%s', 'needs_review', $total, $total > 0 && $erased ? ' (not erased: check these rows by hand)' : ''));

        foreach ($review as $key => $r) {
            $location = SubjectData::displayKey((string) $key);

            foreach ($r['rows'] as $row) {
                $this->line(sprintf('  %-17s %s %s', $location, $row['id'], $row['reason']));
            }
            if ($r['overflow'] > 0 && $r['next'] === null) {
                $this->line(sprintf('  %-17s +%d more, the rest is in the package (this command cannot page it)', $location, $r['overflow']));
            } elseif ($r['overflow'] > 0) {
                $this->line(sprintf('  %-17s +%d more, next page: afina:subject:review %s--location=%s --after=%s', $location, $r['overflow'],
                    $erasureId === null ? '' : "--erasure={$erasureId} ", $location, $r['next'] ?? ''));
            }
        }
    }

    protected function notShared(): void
    {
        if (SharedSubject::hasListeners()) {
            $this->line('Other packages were not asked: export and erase are shared only with privacy.shared_subject on.');
        }
    }

    /** @return string|false|null false when malformed */
    private function email(): string|false|null
    {
        $email = trim((string) $this->option('email'));

        return $email === '' ? null : (filter_var($email, FILTER_VALIDATE_EMAIL) === false ? false : $email);
    }

    /** @return string|false|null false when malformed */
    private function user(): string|false|null
    {
        $user = trim((string) $this->option('user'));

        return $user === '' ? null : (preg_match('/^[1-9][0-9]{0,18}$/D', $user) === 1 ? $user : false);
    }
}
