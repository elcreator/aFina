<?php

namespace Elcreator\aFina\BuyerMail;

use Elcreator\aFina\Advice\DecisionEvidence;
use Elcreator\aFina\Settings\SettingDecision;
use Elcreator\aFina\Settings\SettingException;
use Elcreator\aFina\Settings\SettingKey;
use Elcreator\aFina\Settings\SettingState;
use Elcreator\aFina\Settings\StoredSettingKind;
use Illuminate\Support\Facades\DB;

/**
 * The texts of the e-mails aFina sends to buyers, one setting per purpose and language, the same for live and test:
 * `['subject' => ..., 'body' => HTML]`, see {@see MailTemplate}. Null is the text shipped in lang/<language>/buyer_mail.php.
 * An agent may preview a change; only a person applies one.
 */
final class MailTemplateSetting extends StoredSettingKind
{
    public const KIND = 'buyer_mail_template';
    public const MAX_SUBJECT = 200;
    /** Bytes. */
    public const MAX_BODY = 100 * 1024;

    private const LANGUAGE = '/^[a-z]{2,3}(-[a-z0-9]{2,8})?$/D';

    public static function key(string $purpose, string $language): SettingKey
    {
        return new SettingKey(self::KIND, "{$purpose}.{$language}");
    }

    public function kind(): string
    {
        return self::KIND;
    }

    /**
     * The text in the first of the languages that has one, stored or shipped; null when none has.
     *
     * @param list<string> $languages
     * @return array{subject: string, body: string, language: string}|null
     */
    public function find(string $purpose, array $languages): ?array
    {
        foreach ($languages as $language) {
            $text = preg_match(self::LANGUAGE, $language) === 1 ? $this->value(self::key($purpose, $language)) ?? self::shipped($purpose, $language) : null;

            if (is_array($text)) {
                return ['subject' => (string) $text['subject'], 'body' => (string) $text['body'], 'language' => $language];
            }
        }

        return null;
    }

    /** @return array{subject: string, body: string}|null */
    public static function shipped(string $purpose, string $language): ?array
    {
        $file = dirname(__DIR__, 2) . "/lang/{$language}/buyer_mail.php";

        return preg_match(self::LANGUAGE, $language) === 1 && is_file($file) ? (require $file)[$purpose] ?? null : null;
    }

    /**
     * The languages to look for a text in: the order's, the site's, English, each also without its region.
     *
     * @return list<string>
     */
    public static function languages(?string ...$codes): array
    {
        $languages = [];

        foreach ([...$codes, 'en'] as $code) {
            $code = strtolower(str_replace('_', '-', trim((string) $code)));

            if (preg_match(self::LANGUAGE, $code) === 1) {
                array_push($languages, $code, explode('-', $code)[0]);
            }
        }

        return array_values(array_unique($languages));
    }

    public function validate(SettingKey $key, mixed $value, SettingState $current, bool $remote): mixed
    {
        $refuse = static fn (string $why) => new SettingException(SettingException::INVALID, $why, $key);
        [$purpose, $language] = explode('.', $key->id, 2) + [1 => ''];

        if (!in_array($purpose, BuyerMail::PURPOSES, true) || preg_match(self::LANGUAGE, $language) !== 1 || $key->environment !== '' || $key->connectionId !== '') {
            throw $refuse('The id of a text is its purpose and language, such as invoice.en, without an environment or a connection.');
        }

        if ($value === null) {
            return null;
        }

        if (!is_array($value) || array_diff(array_keys($value), ['subject', 'body']) !== [] || !is_string($value['subject'] ?? null) || !is_string($value['body'] ?? null)) {
            throw $refuse('A text has a subject and a body.');
        }

        $subject = trim($value['subject']);
        $body = MailTemplate::normalized(trim($value['body']));

        if (!mb_check_encoding($subject . $body, 'UTF-8') || $subject === '' || mb_strlen($subject) > self::MAX_SUBJECT || preg_match('/[\x00-\x1F\x7F]/', $subject) === 1) {
            throw $refuse('The subject is one line of 1 to ' . self::MAX_SUBJECT . ' characters.');
        }

        if ($body === '' || strlen($body) > self::MAX_BODY) {
            throw $refuse('The body is 1 to ' . self::MAX_BODY . ' bytes of HTML. Link pictures instead of pasting them.');
        }

        foreach (['subject' => $subject, 'body' => $body] as $part => $text) {
            if (($problem = MailTemplate::problem($purpose, $text)) !== null) {
                throw $refuse("The {$part} cannot be used. {$problem}");
            }
        }

        return ['subject' => $subject, 'body' => $body];
    }

    public function write(SettingKey $key, mixed $value, SettingState $current, SettingDecision $decision): void
    {
        if (DecisionEvidence::roleOf((string) $decision->actor) === DecisionEvidence::AGENT) {
            throw new SettingException(SettingException::INVALID, 'Only a person changes the texts of e-mails to buyers.', $key);
        }

        parent::write($key, $value, $current, $decision);
    }

    public function watched(): iterable
    {
        foreach (DB::table('afina_settings')->where('kind', self::KIND)->orderBy('id')->pluck('setting_id') as $id) {
            yield new SettingKey(self::KIND, (string) $id);
        }
    }

    /** Every buyer gets these texts. */
    protected function openText(): int
    {
        return self::MAX_BODY;
    }

    protected function fileValue(SettingKey $key): mixed
    {
        return null;
    }

    protected function label(SettingKey $key): string
    {
        return "Text of e-mails to buyers ({$key->id})";
    }
}
