<?php

namespace Elcreator\aFina\Settings;

use Elcreator\aFina\Review\ReviewException;
use Elcreator\aFina\Review\ReviewItem;
use Elcreator\aFina\Review\ReviewSource;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Review source `settings`: planned changes whose date came without them being applied. Closing one applies nothing;
 * the operator makes a new change, or leaves the settings as they are.
 */
final class SettingReviews implements ReviewSource
{
    public const KEY = 'settings';
    public const CODE = 'SETTING_CHANGE_NOT_APPLIED';

    public function __construct(private SettingChanges $changes, private SettingHistory $history, private ?Translator $translator = null)
    {
    }

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'aFina::global.review_settings';
    }

    public function openCount(?\DateTimeInterface $since = null): int
    {
        return $this->history->installed() ? $this->query()->when($since !== null, static fn (Builder $q) => $q->where('effective_at', '>=', SettingClock::write($since)))->count() : 0;
    }

    public function open(int $page, array $filters = []): array
    {
        if (!$this->history->installed() || !in_array($filters['code'] ?? self::CODE, ['', self::CODE], true)) {
            return [];
        }

        return $this->query()->orderBy('effective_at')->orderBy('id')->forPage(max(1, $page), self::PAGE_SIZE)->get()
            ->map(fn (object $row) => $this->item(SettingChange::fromRow($row)))->all();
    }

    public function resolve(string $id, string $actor, string $reason): void
    {
        try {
            if (!ctype_digit($id) || strlen($id) > 18 || $this->history->change((int) $id)?->status !== SettingChange::NEEDS_REVIEW) {
                throw new ReviewException('The change does not need a review any more.');
            }

            $this->changes->cancel((int) $id, $actor, $reason);
        } catch (SettingException $e) {
            throw new ReviewException('The change does not need a review any more.', 0, $e);
        }
    }

    public function dismiss(string $id, string $actor, string $reason): void
    {
        $this->resolve($id, $actor, $reason);
    }

    private function item(SettingChange $change): ReviewItem
    {
        $labels = array_values(array_unique(array_column($change->proposal, 'label')));

        return new ReviewItem((string) $change->id, self::CODE, 'setting_change:' . $change->id, $change->effectiveAt ?? $change->decidedAt,
            $this->text('review_settings_title', ['date' => (string) $change->effectiveOn], 'A change of settings planned for :date was not applied'),
            $this->text('review_settings_remedy', [], 'Nothing of it was applied. Look at the settings as they are now and make the change again if it still holds. Then close this review.'),
            ['settings' => implode(', ', $labels), 'why' => $change->message, 'time_zone' => $change->timeZone, 'decided_by' => $change->actor]);
    }

    /** @param array<string, string> $replace */
    private function text(string $key, array $replace, string $fallback): string
    {
        $text = $this->translator?->get('aFina::global.' . $key, $replace);

        return is_string($text) && !str_contains($text, 'aFina::') ? $text : strtr($fallback, array_combine(array_map(static fn ($k) => ':' . $k, array_keys($replace)), $replace));
    }

    private function query(): Builder
    {
        return DB::connection()->table('afina_setting_changes')->where('status', SettingChange::NEEDS_REVIEW);
    }
}
